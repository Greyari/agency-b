<?php

namespace App\Console\Commands;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\PortCall;
use App\Support\AttachmentStorage;
use App\Support\SampleInvoiceReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Import the real PT. AST invoices listed in config/agency.php (sample_invoices) from
 * imports/ on the attachments disk — Blob agency-invoices/imports/ on Azure.
 *
 * Only what the workbook holds is written: the client (name, address, Attn, phone),
 * the vessel name, one port call joining them, the invoice and its lines (cost 0, no
 * category — Finance fills both). Anything the file does not say stays empty.
 *
 * Idempotent and never destructive: an invoice whose number and type already exist,
 * even soft-deleted, is skipped, and an existing client or vessel of the same name is
 * reused as it is. Each invoice is written in its own transaction; a failure is logged
 * with the [IMPORT-ERROR] prefix and the remaining invoices are still imported.
 *
 * In production it runs only with --confirm set to config agency.import_confirm_token,
 * which the container entrypoint passes from IMPORT_CONFIRM.
 */
class ImportSampleDataCommand extends Command
{
    private const CREATED_BY = 'agency:import-sample-data';

    protected $signature = 'agency:import-sample-data
        {--confirm= : Required in production: the import confirmation value (IMPORT_CONFIRM)}';

    protected $description = 'Import the real PT. AST invoices from imports/ on the attachments disk; existing ones are skipped';

    public function handle(SampleInvoiceReader $reader): int
    {
        if ($this->laravel->isProduction() && $this->option('confirm') !== config('agency.import_confirm_token')) {
            $this->importError('IMPORT_CONFIRM does not match the expected value; nothing was imported.');

            return self::FAILURE;
        }

        $failed = false;

        foreach (config('agency.sample_invoices', []) as $entry) {
            try {
                $this->importOne($reader, $entry);
            } catch (Throwable $e) {
                $failed = true;
                $this->importError("{$entry['file']} ({$entry['invoice_number']}): {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array{file: string, sheet: string, invoice_number: string, type: string, status: string, port_call_status: string}  $entry
     */
    private function importOne(SampleInvoiceReader $reader, array $entry): void
    {
        $number = $entry['invoice_number'];

        if (Invoice::withTrashed()->where('invoice_number', $number)->where('type', $entry['type'])->exists()) {
            $this->line("[IMPORT] {$number} ({$entry['type']}) already exists; skipped.");

            return;
        }

        $sheet = $this->readWorkbook($reader, $entry);

        if ($sheet['invoice_number'] !== null && $sheet['invoice_number'] !== $number) {
            throw new RuntimeException("the sheet prints invoice number {$sheet['invoice_number']}, not {$number}.");
        }
        if (! in_array($sheet['currency'], Invoice::CURRENCIES, true)) {
            throw new RuntimeException('no supported currency found on the sheet.');
        }
        if ($sheet['vessel'] === null || $sheet['vessel'] === '') {
            throw new RuntimeException('no Subject (vessel) found on the sheet.');
        }
        if (mb_strlen((string) $sheet['client']['contact_phone']) > 50) {
            throw new RuntimeException('the client phone is longer than the 50 characters the column holds.');
        }

        $invoice = DB::transaction(function () use ($entry, $number, $sheet) {
            $client = $this->client($sheet['client']);
            $vessel = $this->vessel($sheet['vessel']);

            $call = new PortCall([
                'agency_vessel_id' => $vessel->id,
                'vessel_name' => $sheet['vessel'],
                'owner_id' => $client->id,
                'owner_name' => $client->name,
                'status' => $entry['port_call_status'],
            ]);
            $call->created_by = self::CREATED_BY;
            $call->save();

            $invoice = new Invoice([
                'port_call_id' => $call->id,
                'client_id' => $client->id,
                'invoice_number' => $number,
                'type' => $entry['type'],
                'currency' => $sheet['currency'],
                'invoice_date' => $sheet['invoice_date'],
                'billed_to' => $client->name,
                'status' => $entry['status'],
            ]);
            $invoice->created_by = self::CREATED_BY;
            $invoice->save();

            foreach ($sheet['lines'] as $i => $line) {
                $invoice->lines()->create([
                    'description' => $line['description'],
                    'amount' => round($line['amount'], 2),
                    'cost' => 0,
                    'category_id' => null,
                    'sort_order' => $i,
                ]);
            }
            $invoice->recalculateTotal();

            return $invoice;
        });

        $this->info(sprintf('[IMPORT] %s (%s): %d lines, total %s %s.',
            $number, $entry['type'], count($sheet['lines']), $invoice->currency, $invoice->fresh()->total));
    }

    /**
     * @param  array{file: string, sheet: string}  $entry
     * @return array<string, mixed>
     */
    private function readWorkbook(SampleInvoiceReader $reader, array $entry): array
    {
        $path = trim((string) config('agency.import_path', 'imports'), '/').'/'.$entry['file'];
        $disk = AttachmentStorage::disk();

        if (! $disk->exists($path)) {
            throw new RuntimeException("{$path} was not found on the attachments disk.");
        }

        // PhpSpreadsheet reads from a local path; the copy carries the .xlsx extension it
        // uses to pick a reader, and both temp files go once read.
        $base = tempnam(sys_get_temp_dir(), 'agency-import');
        $tmp = $base.'.xlsx';
        file_put_contents($tmp, $disk->get($path));

        try {
            return $reader->read($tmp, $entry['sheet']);
        } finally {
            @unlink($tmp);
            @unlink($base);
        }
    }

    /**
     * @param  array{name: string, address: ?string, contact_name: ?string, contact_phone: ?string}  $data
     */
    private function client(array $data): Client
    {
        $existing = Client::whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])->first();
        if ($existing) {
            return $existing;
        }

        $client = new Client([
            'name' => $data['name'],
            'billing_address' => $data['address'],
            'contact_name' => $data['contact_name'],
            'contact_phone' => $data['contact_phone'],
            'is_active' => true,
        ]);
        $client->created_by = self::CREATED_BY;
        $client->save();

        return $client;
    }

    private function vessel(string $name): AgencyVessel
    {
        $existing = AgencyVessel::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($existing) {
            return $existing;
        }

        $vessel = new AgencyVessel(['name' => $name, 'is_active' => true]);
        $vessel->created_by = self::CREATED_BY;
        $vessel->save();

        return $vessel;
    }

    private function importError(string $message): void
    {
        $this->error("[IMPORT-ERROR] {$message}");
        Log::error("[IMPORT-ERROR] {$message}");
    }
}

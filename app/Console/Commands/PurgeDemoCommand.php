<?php

namespace App\Console\Commands;

use App\Console\Concerns\GuardsProductionRuns;
use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineAttachment;
use App\Models\PortCall;
use App\Support\AttachmentStorage;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Permanently remove the demo data before go-live.
 *
 * Demo port calls are the rows agency:seed-demo created (created_by = demo-seed).
 * Everything hanging off them goes too, whoever added it during the walkthrough:
 * invoices, lines, attachments (and their files), follow-ups, activity log entries.
 * Demo clients and vessels go only when no remaining port call or invoice uses them;
 * those still in use are kept and listed. Categories and user accounts are never touched.
 */
class PurgeDemoCommand extends Command
{
    use GuardsProductionRuns;

    protected $signature = 'agency:purge-demo
        {--dry-run : Report what would be deleted without deleting anything}
        {--force : Required in production, where the command still asks for confirmation}';

    protected $description = 'Permanently delete the demo data created by agency:seed-demo';

    public function handle(): int
    {
        $callIds = PortCall::withTrashed()->where('created_by', DemoDataSeeder::MARKER)->pluck('id');
        $invoiceIds = Invoice::withTrashed()->whereIn('port_call_id', $callIds)->pluck('id');
        $lineIds = InvoiceLine::withTrashed()->whereIn('invoice_id', $invoiceIds)->pluck('id');
        $attachments = InvoiceLineAttachment::whereIn('invoice_line_id', $lineIds)->get(['id', 'file_path']);

        $this->table(['Demo rows', 'Count'], [
            ['port calls', $callIds->count()],
            ['invoices', $invoiceIds->count()],
            ['invoice lines', $lineIds->count()],
            ['attachments', $attachments->count()],
        ]);

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was deleted.');

            return self::SUCCESS;
        }

        if (! $this->confirmProductionRun('Permanently delete all DEMO data from this PRODUCTION database?')) {
            return self::FAILURE;
        }

        $kept = DB::transaction(function () use ($callIds, $invoiceIds, $lineIds, $attachments) {
            // Query-builder deletes: no model events, so no soft deletes or cascades fire.
            DB::table('activity_log')
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('subject_type', Invoice::class)->whereIn('subject_id', $invoiceIds))
                    ->orWhere(fn ($q) => $q->where('subject_type', InvoiceLine::class)->whereIn('subject_id', $lineIds)))
                ->delete();
            DB::table('invoice_line_attachments')->whereIn('id', $attachments->pluck('id'))->delete();
            DB::table('invoice_lines')->whereIn('id', $lineIds)->delete();
            DB::table('invoices')->whereIn('id', $invoiceIds)->delete();
            DB::table('follow_ups')->whereIn('port_call_id', $callIds)->delete();
            DB::table('port_calls')->whereIn('id', $callIds)->delete();

            return [...$this->purgeUnusedClients(), ...$this->purgeUnusedVessels()];
        });

        // Files go after the commit, and only when no remaining record points at them.
        foreach ($attachments->pluck('file_path')->filter()->unique() as $path) {
            if (! InvoiceLineAttachment::where('file_path', $path)->exists()) {
                AttachmentStorage::disk()->delete($path);
            }
        }

        foreach ($kept as $note) {
            $this->warn($note);
        }
        $this->info('Demo data removed.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function purgeUnusedClients(): array
    {
        $kept = [];

        foreach (Client::withTrashed()->where('created_by', DemoDataSeeder::MARKER)->get() as $client) {
            $inUse = DB::table('port_calls')->where('owner_id', $client->id)->exists()
                || DB::table('invoices')->where('client_id', $client->id)->exists();

            $inUse
                ? $kept[] = "Kept demo client \"{$client->name}\": real data uses it."
                : DB::table('clients')->where('id', $client->id)->delete();
        }

        return $kept;
    }

    /** @return list<string> */
    private function purgeUnusedVessels(): array
    {
        $kept = [];

        foreach (AgencyVessel::withTrashed()->where('created_by', DemoDataSeeder::MARKER)->get() as $vessel) {
            DB::table('port_calls')->where('agency_vessel_id', $vessel->id)->exists()
                ? $kept[] = "Kept demo vessel \"{$vessel->name}\": real data uses it."
                : DB::table('agency_vessels')->where('id', $vessel->id)->delete();
        }

        return $kept;
    }
}

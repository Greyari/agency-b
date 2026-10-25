<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\PortCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * agency:import-sample-data on a synthetic workbook laid out like the PT. AST invoices
 * (no personal data). The real workbooks are covered by SampleInvoiceReaderTest.
 */
class ImportSampleDataTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '0001/AST.INV/I/2026';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'filesystems.attachments' => 'local',
            'agency.sample_invoices' => [$this->entry('test.xlsx')],
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function entry(string $file, string $number = self::NUMBER): array
    {
        return [
            'file' => $file, 'sheet' => 'Invoice', 'invoice_number' => $number,
            'type' => 'proforma', 'status' => 'sent', 'port_call_status' => 'departed',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides  cell => value
     */
    private function upload(string $file, array $overrides = []): void
    {
        $cells = [
            'A9' => 'To :', 'B9' => 'ACME MARINE PTE LTD',
            'B10' => '1 Harbour Road, Singapore 000001',
            'B11' => 'Tel. +65 0000 0000',
            'A12' => 'Attn :', 'B12' => 'Accounts Department',
            'A14' => 'PROFORMA INVOICE',
            'C16' => 'Invoice No.', 'D16' => ': '.self::NUMBER,
            'C17' => 'Date', 'D17' => ': 05th Jan 2026',
            'C18' => 'Subject', 'D18' => ': MV TEST VESSEL (In)',
            'A20' => 'No', 'B20' => 'Date', 'C20' => 'Description', 'D20' => 'Amount',
            'D21' => '( USD )',
            'A23' => 1, 'B23' => '02.01.2026', 'C23' => 'Agency Fee', 'D23' => 1000,
            'C24' => 'after disc. 5%',
            'A26' => 2, 'C26' => 'Visa for :',
            'B27' => '03.01.2026', 'C27' => 'Crew One', 'D27' => 100.5,
            'B28' => '04.01.2026', 'C28' => 'Crew Two', 'D28' => 100.25,
            'A30' => 'GRAND TOTAL', 'D30' => 1200.75,
            ...$overrides,
        ];

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Invoice');
        foreach ($cells as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($book))->save($tmp);
        Storage::disk('local')->put("imports/{$file}", file_get_contents($tmp));
        unlink($tmp);
    }

    public function test_it_imports_the_invoice_with_its_client_vessel_and_lines(): void
    {
        $this->upload('test.xlsx');

        $this->artisan('agency:import-sample-data')->assertSuccessful();

        $invoice = Invoice::with('lines', 'portCall', 'client')->sole();
        $this->assertSame(self::NUMBER, $invoice->invoice_number);
        $this->assertSame('proforma', $invoice->type);
        $this->assertSame('sent', $invoice->status);
        $this->assertSame('USD', $invoice->currency);
        $this->assertSame('2026-01-05', $invoice->invoice_date->toDateString());
        $this->assertSame('1200.75', $invoice->total);
        $this->assertSame('ACME MARINE PTE LTD', $invoice->billed_to);

        $this->assertSame('ACME MARINE PTE LTD', $invoice->client->name);
        $this->assertSame('1 Harbour Road, Singapore 000001', $invoice->client->billing_address);
        $this->assertSame('Accounts Department', $invoice->client->contact_name);
        $this->assertSame('Tel. +65 0000 0000', $invoice->client->contact_phone);

        $this->assertSame('MV TEST VESSEL', $invoice->portCall->vessel_name);
        $this->assertSame('departed', $invoice->portCall->status);
        $this->assertNull($invoice->portCall->eta);
        $this->assertSame($invoice->client_id, $invoice->portCall->owner_id);

        $this->assertSame([
            "[02.01.2026] Agency Fee\nafter disc. 5%",
            "[03.01.2026] Visa for :\nCrew One",
            "[04.01.2026] Visa for :\nCrew Two",
        ], $invoice->lines->pluck('description')->all());
        $this->assertSame(['0.00'], $invoice->lines->pluck('cost')->unique()->values()->all());
        $this->assertSame([null], $invoice->lines->pluck('category_id')->unique()->values()->all());
    }

    public function test_a_second_run_changes_nothing_finance_edited(): void
    {
        $this->upload('test.xlsx');
        $this->artisan('agency:import-sample-data')->assertSuccessful();

        $line = Invoice::sole()->lines()->first();
        $line->update(['amount' => 999, 'cost' => 400]);

        $this->artisan('agency:import-sample-data')->assertSuccessful();

        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, PortCall::count());
        $this->assertSame(1, Client::count());
        $this->assertSame(1, AgencyVessel::count());
        $this->assertSame('999.00', $line->fresh()->amount);
    }

    public function test_an_invoice_finance_deleted_is_not_imported_again(): void
    {
        $this->upload('test.xlsx');
        $this->artisan('agency:import-sample-data')->assertSuccessful();
        Invoice::sole()->delete();

        $this->artisan('agency:import-sample-data')->assertSuccessful();

        $this->assertSame(0, Invoice::count());
        $this->assertSame(1, Invoice::withTrashed()->count());
    }

    public function test_an_existing_client_is_reused_and_left_unchanged(): void
    {
        $client = Client::create(['name' => 'Acme Marine Pte Ltd', 'billing_address' => 'Edited by Ops']);
        $this->upload('test.xlsx');

        $this->artisan('agency:import-sample-data')->assertSuccessful();

        $this->assertSame(1, Client::count());
        $this->assertSame('Edited by Ops', $client->fresh()->billing_address);
        $this->assertSame($client->id, Invoice::sole()->client_id);
    }

    public function test_production_imports_only_with_the_confirm_token(): void
    {
        $this->app['env'] = 'production';
        $this->upload('test.xlsx');

        $this->artisan('agency:import-sample-data', ['--confirm' => 'wrong'])
            ->expectsOutputToContain('[IMPORT-ERROR]')
            ->assertFailed();
        $this->assertSame(0, Invoice::count());

        $this->artisan('agency:import-sample-data', ['--confirm' => config('agency.import_confirm_token')])
            ->assertSuccessful();
        $this->assertSame(1, Invoice::count());
    }

    public function test_a_missing_workbook_is_reported_and_the_rest_still_imported(): void
    {
        config(['agency.sample_invoices' => [$this->entry('missing.xlsx', '0002/AST.INV/I/2026'), $this->entry('test.xlsx')]]);
        $this->upload('test.xlsx');

        $this->artisan('agency:import-sample-data')
            ->expectsOutputToContain('[IMPORT-ERROR]')
            ->assertFailed();

        $this->assertSame(self::NUMBER, Invoice::sole()->invoice_number);
    }

    public function test_a_sheet_printing_another_number_is_refused(): void
    {
        config(['agency.sample_invoices' => [$this->entry('test.xlsx', '0999/AST.INV/I/2026')]]);
        $this->upload('test.xlsx');

        $this->artisan('agency:import-sample-data')
            ->expectsOutputToContain('[IMPORT-ERROR]')
            ->assertFailed();

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, PortCall::count());
    }

    public function test_lines_that_miss_the_grand_total_are_refused(): void
    {
        $this->upload('test.xlsx', ['D30' => 1300]);

        $this->artisan('agency:import-sample-data')
            ->expectsOutputToContain('[IMPORT-ERROR]')
            ->assertFailed();

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, Client::count());
    }
}

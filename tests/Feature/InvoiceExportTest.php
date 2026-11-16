<?php

namespace Tests\Feature;

use App\Exports\InvoicesExport;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/**
 * The "Export data" button on the invoices page. One row per invoice. The Excel path used to be a PHP fatal error (class
 * declared incompatibly with maatwebsite/excel 4), which no test noticed because nothing ever called the endpoint.
 */
final class InvoiceExportTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    private User $user;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Finance');
        $this->billingSetup();
        $this->jo = $this->jobOrderFor($this->client('Export Client'));
    }

    /** @param  array<string, mixed>  $filters */
    private function workbook(array $filters = []): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'inv').'.xlsx';
        file_put_contents($path, Excel::raw(new InvoicesExport($filters), ExcelWriter::XLSX));

        try {
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }

    /** @return list<list<mixed>> */
    private function rows(array $filters = []): array
    {
        return $this->workbook($filters)->getActiveSheet()->toArray();
    }

    public function test_the_workbook_has_the_headings_and_one_row_per_invoice(): void
    {
        $item = $this->costedItem($this->jo, '150.00', '40.00', 'Pilotage', ['description' => 'Pilot fee']);
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item), ['description' => 'Goodwill', 'amount' => '-10.00']], ['invoiceDate' => '2026-11-05']);

        $rows = $this->rows();

        $this->assertSame(
            ['Invoice Number', 'Type', 'Status', 'Currency', 'Total', 'Client', 'Job Order', 'Vessel', 'Invoice Date', 'Due Date', 'Lines (Category: Amount)'],
            $rows[0],
        );
        $this->assertCount(2, $rows, 'a header and one row, however many lines the invoice has');
        $this->assertSame('0001/AST.INV/XI/2026', $rows[1][0]);
        $this->assertSame('pre_departure', $rows[1][1]);
        $this->assertSame('sent', $rows[1][2]);
        $this->assertSame('USD', $rows[1][3]);
        $this->assertEquals('140', $rows[1][4]);
        $this->assertSame('Export Client', $rows[1][5]);
        $this->assertSame($this->jo->fresh()->jo_number, $rows[1][6]);
        $this->assertSame('MV CATALOG', $rows[1][7]);
        $this->assertSame('2026-11-05', $rows[1][8]);
        $this->assertNull($rows[1][9], 'a client without payment terms has no due date');
        $this->assertSame('Pilot fee (Pilotage): 150.00, Goodwill (Discount): -10.00', $rows[1][10]);
        $this->assertStringNotContainsString('40.00', (string) $rows[1][10], 'no cost');
        $this->assertSame($sent->id, Invoice::firstOrFail()->id);
    }

    public function test_a_revision_exports_with_its_revision_number(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))], ['invoiceDate' => '2026-11-05']);
        $this->travel(5)->seconds();
        $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'x'])->assertCreated();

        $rows = $this->rows();

        $this->assertSame(['0001/AST.INV/XI/2026-R1', '0001/AST.INV/XI/2026'], [$rows[1][0], $rows[2][0]], 'newest first, like the list');
        $this->assertSame(['draft', 'void'], [$rows[1][2], $rows[2][2]]);
    }

    public function test_a_draft_without_a_number_exports_an_empty_number(): void
    {
        $this->postDraft($this->jo, [])->assertCreated();

        $rows = $this->rows();

        $this->assertCount(2, $rows);
        $this->assertNull($rows[1][0]);
        $this->assertSame('draft', $rows[1][2]);
        $this->assertEquals('0', $rows[1][4]);
    }

    public function test_the_client_is_the_frozen_one_once_issued(): void
    {
        $this->jo->client()->update(['legal_name' => 'PT Export Legal']);
        $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))], ['invoiceDate' => '2026-11-05']);
        $this->jo->client()->update(['legal_name' => 'PT Renamed']);

        $this->assertSame('PT Export Legal', $this->rows()[1][5]);
    }

    public function test_a_description_that_starts_like_a_formula_comes_out_as_text(): void
    {
        $this->sentInvoice($this->jo, [
            $this->billLine($this->readyItem($this->jo, '10.00', ['description' => '=HYPERLINK("http://evil.test","x")'])),
        ], ['invoiceDate' => '2026-11-05']);
        $this->jo->update(['vessel_name' => '@SUM(1)']);

        $sheet = $this->workbook()->getActiveSheet();
        $cell = $sheet->getCell('K2');

        $this->assertSame('s', $cell->getDataType(), 'a string, not a formula');
        $this->assertStringStartsWith("'=HYPERLINK", (string) $cell->getValue());
        $this->assertStringStartsWith("'@SUM", (string) $sheet->getCell('H2')->getValue(), 'the vessel column too');
    }

    public function test_a_client_name_that_starts_like_a_formula_is_text_too(): void
    {
        $evil = $this->jobOrderFor($this->client('+1+1'));
        $this->postDraft($evil, [])->assertCreated();

        $sheet = $this->workbook()->getActiveSheet();
        $found = false;

        foreach ($sheet->toArray() as $row) {
            if (str_contains((string) $row[5], '+1+1')) {
                $found = true;
                $this->assertSame("'+1+1", $row[5]);
            }
        }

        $this->assertTrue($found);
    }

    public function test_a_huge_lines_cell_is_cut_below_the_spreadsheet_limit(): void
    {
        $invoice = Invoice::create(['job_order_id' => $this->jo->id, 'type' => 'additional', 'status' => 'draft', 'currency' => 'USD', 'invoice_date' => '2026-11-05']);

        for ($i = 0; $i < 150; $i++) {
            InvoiceLine::create(['invoice_id' => $invoice->id, 'description' => str_repeat('x', 300).$i, 'amount' => '1.00', 'sort_order' => $i]);
        }

        $cell = (string) $this->workbook()->getActiveSheet()->getCell('K2')->getValue();

        $this->assertLessThan(32767, mb_strlen($cell), 'a spreadsheet cell holds 32,767 characters');
        $this->assertGreaterThan(30000, mb_strlen($cell), 'cut, not dropped');
    }

    public function test_the_filters_narrow_the_rows(): void
    {
        $other = $this->jobOrderFor($this->client('Other Client'), 'IDR');
        $paid = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))], ['invoiceDate' => '2026-10-05']);
        $this->postJson("/api/v1/invoices/{$paid->id}/mark-paid")->assertOk();
        $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '20.00'))], ['invoiceDate' => '2026-11-05', 'type' => 'additional']);
        $this->sentInvoice($other, [$this->billLine($this->readyItem($other, '30.00'))], ['invoiceDate' => '2026-11-06']);

        $this->assertCount(4, $this->rows());
        $this->assertCount(2, $this->rows(['status' => 'paid']));
        $this->assertCount(2, $this->rows(['currency' => 'IDR']));
        $this->assertCount(2, $this->rows(['type' => 'additional']));
        $this->assertCount(3, $this->rows(['from' => '2026-11-01']));
        $this->assertCount(2, $this->rows(['to' => '2026-10-31']));
        $this->assertCount(3, $this->rows(['jobOrderId' => $this->jo->id]));
        $this->assertCount(2, $this->rows(['clientId' => $other->owner_id]));
        $this->assertCount(2, $this->rows(['search' => 'Other Client']));
        $this->assertCount(1, $this->rows(['search' => 'no such thing']), 'only the header');
    }

    /* ── the endpoint ──────────────────────────────────────────────────────── */

    public function test_the_endpoint_serves_an_excel_download_that_follows_the_query_string(): void
    {
        $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))], ['invoiceDate' => '2026-10-05']);
        $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '20.00'))], ['invoiceDate' => '2026-11-05']);

        $response = $this->get('/api/v1/invoices/export?format=xlsx&from=2026-11-01')->assertOk();

        $this->assertStringContainsString('invoices.xlsx', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));
        $this->assertCount(2, $this->downloadedRows($response), 'a header and the one invoice from November');
    }

    public function test_excel_is_the_default_format(): void
    {
        $this->get('/api/v1/invoices/export')->assertOk()->assertHeader('content-disposition');
        $this->assertSame('xlsx', Activity::where('event', 'invoices.exported')->firstOrFail()->properties['format']);
    }

    public function test_the_endpoint_serves_a_pdf_download_of_one_row_per_invoice(): void
    {
        $item = $this->readyItem($this->jo, '10.00', ['description' => 'A line that must not be listed']);
        $this->sentInvoice($this->jo, [$this->billLine($item)], ['invoiceDate' => '2026-11-05']);

        $response = $this->get('/api/v1/invoices/export?format=pdf')->assertOk();

        $this->assertStringContainsString('invoices.pdf', $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_the_pdf_view_lists_the_invoice_and_no_line_text_or_cost(): void
    {
        $item = $this->costedItem($this->jo, '10.00', '7654.32', 'Secret Category', ['description' => 'A line that must not be listed']);
        $this->sentInvoice($this->jo, [$this->billLine($item)], ['invoiceDate' => '2026-11-05']);

        $invoices = Invoice::query()->with('jobOrder:id,jo_number,vessel_name,owner_name')->withSum('lines as lines_sum', 'amount')->get();
        $html = view('exports.invoices', ['invoices' => $invoices])->render();

        foreach (['Invoice Number', 'Type', 'Status', 'Currency', 'Total', 'Client', 'Job Order', 'Vessel', 'Invoice Date', 'Due Date', '0001/AST.INV/XI/2026', 'MV CATALOG', '10.00', 'DejaVu Sans'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        foreach (['A line that must not be listed', 'Secret Category', '7654.32'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
    }

    public function test_too_many_rows_for_a_pdf_are_refused_and_excel_is_offered(): void
    {
        config(['agency.invoice_pdf_export_limit' => 1]);
        $this->postDraft($this->jo, [])->assertCreated();
        $this->postDraft($this->jo, [])->assertCreated();

        $this->get('/api/v1/invoices/export?format=pdf', ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['format'])
            ->assertJsonPath('errors.format.0', 'Narrow the filters or export Excel.');

        $this->get('/api/v1/invoices/export?format=xlsx')->assertOk();
        config(['agency.invoice_pdf_export_limit' => 2]);
        $this->get('/api/v1/invoices/export?format=pdf')->assertOk();
    }

    public function test_the_pdf_limit_defaults_to_500(): void
    {
        $this->assertSame(500, config('agency.invoice_pdf_export_limit'));
    }

    public function test_an_unknown_format_or_a_bad_filter_is_a_422(): void
    {
        foreach (['format=doc', 'format=PDF', 'status=nope', 'from=0000-01-01', 'clientId=abc', 'currency=EUR', 'search=a%00b'] as $query) {
            $this->get('/api/v1/invoices/export?'.$query, ['Accept' => 'application/json'])->assertUnprocessable();
        }

        $this->assertSame(0, Activity::where('event', 'invoices.exported')->count(), 'a refused export leaves no trail');
    }

    public function test_every_export_is_recorded_with_its_format_and_row_count(): void
    {
        $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))], ['invoiceDate' => '2026-10-05']);
        $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '20.00'))], ['invoiceDate' => '2026-11-05']);

        $this->get('/api/v1/invoices/export?format=xlsx')->assertOk();
        $this->get('/api/v1/invoices/export?format=pdf&from=2026-11-01')->assertOk();

        $rows = Activity::where('event', 'invoices.exported')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['xlsx', 'pdf'], $rows->map(fn ($row) => $row->properties['format'])->all());
        $this->assertSame([2, 1], $rows->map(fn ($row) => $row->properties['rows'])->all());
        $this->assertSame('export', $rows[0]->log_name);
        $this->assertSame($this->user->id, $rows[0]->causer_id);
        $this->assertNotNull($rows[0]->ip_address);
    }

    public function test_every_signed_in_role_may_export(): void
    {
        foreach (['Admin', 'Ops', 'Finance', 'PR'] as $role) {
            Passport::actingAs(User::factory()->create(['role' => $role]));

            $this->get('/api/v1/invoices/export')->assertOk();
        }
    }

    /** The rows of a downloaded workbook. @return list<list<mixed>> */
    private function downloadedRows(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'inv').'.xlsx';
        file_put_contents($path, $response->streamedContent());

        try {
            return IOFactory::load($path)->getActiveSheet()->toArray();
        } finally {
            unlink($path);
        }
    }
}

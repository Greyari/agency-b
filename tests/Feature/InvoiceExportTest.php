<?php

namespace Tests\Feature;

use App\Exports\InvoicesExport;
use App\Models\AgencyVessel;
use App\Models\Client;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineCategory;
use App\Models\JobOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * The "Export data" button on the invoices page. The Excel path used to be a PHP fatal error (class declared
 * incompatibly with maatwebsite/excel 4), which no test noticed because nothing ever called the endpoint.
 */
class InvoiceExportTest extends TestCase
{
    use RefreshDatabase;

    private function seedInvoice(): void
    {
        $client = Client::create(['name' => 'Export Client']);
        $vessel = AgencyVessel::create(['name' => 'MV EXPORT']);
        $call = JobOrder::create(['agency_vessel_id' => $vessel->id, 'vessel_name' => $vessel->name, 'status' => 'ongoing', 'owner_id' => $client->id, 'owner_name' => $client->name]);
        $invoice = $call->invoices()->create(['client_id' => $client->id, 'invoice_number' => '0001/AST.INV/X/2026', 'type' => 'final', 'status' => 'sent', 'currency' => 'USD', 'total' => 150]);
        $category = InvoiceLineCategory::create(['name' => 'Pilotage']);
        InvoiceLine::create(['invoice_id' => $invoice->id, 'description' => 'Pilot fee', 'amount' => 150, 'category_id' => $category->id]);
    }

    public function test_the_workbook_has_the_headings_and_one_row_per_invoice(): void
    {
        $this->seedInvoice();

        $raw = Excel::raw(new InvoicesExport, ExcelWriter::XLSX);
        $path = tempnam(sys_get_temp_dir(), 'inv').'.xlsx';
        file_put_contents($path, $raw);
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
        unlink($path);

        $this->assertSame(['Invoice Number', 'Status', 'Currency', 'Total', 'Client', 'Lines (Category: Amount)'], $rows[0]);
        $this->assertCount(2, $rows);
        $this->assertSame('0001/AST.INV/X/2026', $rows[1][0]);
        $this->assertSame('Export Client', $rows[1][4]);
        $this->assertStringContainsString('Pilot fee (Pilotage): 150', $rows[1][5]);
    }

    public function test_the_endpoint_serves_an_excel_download(): void
    {
        $this->seedInvoice();
        Passport::actingAs(User::factory()->create(['role' => 'Finance']));

        $response = $this->get('/api/v1/invoices/export?format=xlsx')->assertOk();

        $this->assertStringContainsString('invoices.xlsx', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));
    }

    public function test_the_endpoint_serves_a_pdf_download(): void
    {
        $this->seedInvoice();
        Passport::actingAs(User::factory()->create(['role' => 'Ops']));

        $response = $this->get('/api/v1/invoices/export?format=pdf')->assertOk();

        $this->assertStringContainsString('invoices.pdf', $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }
}

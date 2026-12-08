<?php

namespace Tests\Feature;

use App\Models\AgencyVessel;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\User;
use App\Services\AppSettings;
use App\Services\CompanyProfile;
use App\Services\InvoicePdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\BuildsReportData;
use Tests\TestCase;

/**
 * GET invoices/{id}/pdf. An issued invoice prints what was frozen at issue; a draft prints live data and says so. The text is
 * checked through InvoicePdf::html(), because dompdf compresses what it writes.
 */
final class InvoicePdfTest extends TestCase
{
    use BuildsReportData;
    use RefreshDatabase;

    private User $user;

    private Client $client;

    private JobOrder $jo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->actAs('Admin');
        $this->billingSetup();
        app(AppSettings::class)->put(CompanyProfile::SETTING, [
            'name' => 'PT. Agency Test',
            'tagline' => 'Marine Transport, Vessel Charter',
            'address' => "Jl. Brigjen Katamso\nBatam, Indonesia",
            'npwp' => '01.234.567.8-901.000',
            'phone' => '+62 778 000',
            'fax' => '+62 778 111',
            'email' => 'finance@example.test',
            'website' => 'www.awak.co.id',
        ]);
        $this->client = Client::create([
            'name' => 'Acme', 'legal_name' => 'PT Acme Shipping Indonesia', 'billing_address' => 'Jl. Merdeka 1, Jakarta',
            'contact_name' => 'Budi Santoso', 'contact_email' => 'budi@acme.test', 'contact_phone' => '+62 21 555 0100',
            'payment_terms_days' => 30,
        ]);
        $this->jo = $this->jobOrderFor($this->client);
        $this->jo->update(['location' => 'Batam Anchorage', 'eta' => '2026-11-01', 'etd' => '2026-11-09']);
        AgencyVessel::where('name', 'MV CATALOG')->update(['flag' => 'Panama', 'grt' => '12345']);
    }

    private function html(Invoice $invoice): string
    {
        return app(InvoicePdf::class)->html($invoice->fresh());
    }

    private function sent(array $lines = [], array $over = []): Invoice
    {
        $lines = $lines ?: [$this->billLine($this->readyItem($this->jo, '1000.00', ['description' => 'Pilotage fee']))];

        return $this->sentInvoice($this->jo, $lines, array_merge(['invoiceDate' => '2026-11-05'], $over));
    }

    /* ── the download ──────────────────────────────────────────────────────── */

    public function test_a_download_is_a_pdf_named_after_the_display_number(): void
    {
        $sent = $this->sent();

        $response = $this->get("/api/v1/invoices/{$sent->id}/pdf")->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertStringContainsString('0001-AST.INV-XI-2026.pdf', $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('attachment', $response->headers->get('content-disposition'));
    }

    public function test_a_revision_is_named_with_its_revision_and_a_numberless_draft_with_its_id(): void
    {
        $sent = $this->sent();
        $revision = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Typo'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/invoices/{$revision}/issue")->assertOk();

        $this->assertStringContainsString('0001-AST.INV-XI-2026-R1.pdf', $this->get("/api/v1/invoices/{$revision}/pdf")->assertOk()->headers->get('content-disposition'));
        $this->assertStringContainsString('0001-AST.INV-XI-2026.pdf', $this->get("/api/v1/invoices/{$sent->id}/pdf")->assertOk()->headers->get('content-disposition'));

        $draft = $this->postDraft($this->jo, [])->assertCreated()->json('data.id');
        $this->assertStringContainsString('invoice-draft-'.substr($draft, 0, 8).'.pdf', $this->get("/api/v1/invoices/{$draft}/pdf")->assertOk()->headers->get('content-disposition'));
    }

    public function test_the_file_name_never_holds_a_slash(): void
    {
        $pdf = app(InvoicePdf::class);

        $this->assertSame('0001-AST.INV-XI-2026.pdf', $pdf->fileName($this->sent()));
        $this->assertStringNotContainsString('/', $pdf->fileName(new Invoice(['invoice_number' => '0002/AST.INV/I/2026', 'revision' => 3])));
        $this->assertSame('0002-AST.INV-I-2026-R3.pdf', $pdf->fileName(new Invoice(['invoice_number' => '0002/AST.INV/I/2026', 'revision' => 3])));
        $unnumbered = new Invoice;
        $unnumbered->id = 'abcdef12-0000-0000-0000-000000000000';
        $this->assertSame('invoice-draft-abcdef12.pdf', $pdf->fileName($unnumbered));
    }

    public function test_every_role_may_download_and_the_download_is_on_the_trail(): void
    {
        $sent = $this->sent();

        foreach (['Admin', 'Ops', 'Finance', 'PR'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            Passport::actingAs($user);

            $this->get("/api/v1/invoices/{$sent->id}/pdf")->assertOk();

            $row = Activity::where('event', 'invoice.pdf_downloaded')->where('causer_id', $user->id)->firstOrFail();
            $this->assertSame('export', $row->log_name, $role);
            $this->assertSame($sent->id, $row->subject_id);
            $this->assertSame('0001/AST.INV/XI/2026', $row->properties['display_number']);
            $this->assertSame('sent', $row->properties['status']);
            $this->assertNotNull($row->ip_address);
        }
    }

    public function test_a_malformed_or_unknown_id_is_a_404(): void
    {
        $this->get('/api/v1/invoices/abc/pdf')->assertNotFound();
        $this->get('/api/v1/invoices/'.Str::uuid7().'/pdf')->assertNotFound();
        $this->assertSame(0, Activity::where('event', 'invoice.pdf_downloaded')->count());
    }

    /* ── what is printed ───────────────────────────────────────────────────── */

    public function test_the_page_carries_every_block_of_an_issued_invoice(): void
    {
        $item = $this->readyItem($this->jo, '1000.00', ['description' => 'Pilotage fee', 'service_date' => '2026-11-02']);
        $second = $this->readyItem($this->jo, '250.50', ['description' => 'Launch hire', 'service_date' => '2026-11-04']);
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item), $this->billLine($second), ['description' => 'Goodwill', 'amount' => '-50.50']], [
            'invoiceDate' => '2026-11-05', 'notes' => 'Payment within 30 days',
        ]);

        $html = $this->html($sent);

        foreach ([
            'data:image/png;base64,', 'PT. Agency Test', 'Marine Transport, Vessel Charter',
            'Jl. Brigjen Katamso', '+62 778 000', '+62 778 111', 'finance@example.test', 'www.awak.co.id',
            'INVOICE', '0001/AST.INV/XI/2026', '05th Nov 2026', 'MV CATALOG',
            'PT Acme Shipping Indonesia', 'Jl. Merdeka 1, Jakarta', '+62 21 555 0100', 'budi@acme.test', 'Budi Santoso',
            '02.11.2026', '04.11.2026', 'Pilotage fee', 'Launch hire', 'Goodwill', '1,000.00', '250.50', '-50.50',
            'GRAND TOTAL', '1,200.00', 'USD : One thousand two hundred dollar only',
            'Beneficiary', 'Bank USD', 'PT. Agency Test', 'Location', 'Batam', '111-USD',
            'USD ( United States Dollar )', 'TESTIDJA', 'Payment within 30 days',
            'Additional Information :', 'Port clearance valid for 24 hours',
            'Best Regards,', 'PT. Awak Samudera Transportasi', 'DejaVu Sans',
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        // NPWP, Due date, and the old 7-row Job metadata box are intentionally excluded from the AST PDF.
        $this->assertStringNotContainsString('NPWP', $html);
        $this->assertStringNotContainsString('Due date', $html);
        $this->assertStringNotContainsString($this->jo->fresh()->jo_number, $html);
        $this->assertStringNotContainsString('Batam Anchorage', $html);
    }

    public function test_the_subject_is_the_vessel_name_and_revision_line_prints(): void
    {
        $sent = $this->sentInvoice($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))], ['type' => 'additional', 'invoiceDate' => '2026-11-05']);
        $this->assertStringContainsString('MV CATALOG', $this->html($sent));
        $this->assertStringNotContainsString('Revision', $this->html($sent));

        $revision = $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Typo'])->assertCreated()->json('data.id');

        $this->assertStringContainsString('Revision 1 of 0001/AST.INV/XI/2026', $this->html(Invoice::findOrFail($revision)));
    }

    public function test_user_text_is_escaped(): void
    {
        $sent = $this->sentInvoice($this->jo, [
            $this->billLine($this->readyItem($this->jo, '10.00', ['description' => 'Fee'])),
            ['description' => '<script>alert(1)</script> & "x"', 'amount' => '-1.00'],
        ], ['invoiceDate' => '2026-11-05', 'notes' => '<b>bold</b>']);

        $html = $this->html($sent);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp;', $html);
    }

    public function test_a_wide_amount_prints_with_grouping_and_two_decimals_in_idr(): void
    {
        $idr = $this->jobOrderFor($this->client, 'IDR');
        $item = $this->readyItem($idr, '14000000.00');
        $sent = $this->sentInvoice($idr, [$this->billLine($item)], ['invoiceDate' => '2026-11-05']);

        $html = $this->html($sent);

        $this->assertStringContainsString('14,000,000.00', $html);
        $this->assertStringContainsString('IDR ( Indonesia Rupiah )', $html);
        $this->assertStringContainsString('IDR : Fourteen million rupiah', $html);
        $this->assertStringContainsString('111-IDR', $html);
    }

    /* ── what an issued invoice keeps ──────────────────────────────────────── */

    public function test_an_issued_invoice_prints_what_was_frozen_and_a_draft_prints_what_is_now(): void
    {
        $sent = $this->sent();
        $draft = Invoice::findOrFail($this->postDraft($this->jo, [])->assertCreated()->json('data.id'));

        $this->client->update(['legal_name' => 'PT Acme Renamed', 'billing_address' => 'Jl. Baru 99, Surabaya']);
        BankAccount::where('currency', 'USD')->update(['account_number' => '999-NEW-ACCOUNT', 'swift_code' => 'NEWSWIFT']);
        app(AppSettings::class)->put(CompanyProfile::SETTING, ['name' => 'PT. Renamed Agency', 'address' => 'Singapore']);

        $frozen = $this->html($sent);
        foreach (['PT Acme Shipping Indonesia', 'Jl. Merdeka 1, Jakarta', '111-USD', 'TESTIDJA', 'PT. Agency Test'] as $old) {
            $this->assertStringContainsString($old, $frozen);
        }
        foreach (['PT Acme Renamed', 'Jl. Baru 99', '999-NEW-ACCOUNT', 'NEWSWIFT', 'PT. Renamed Agency'] as $new) {
            $this->assertStringNotContainsString($new, $frozen);
        }

        $live = $this->html($draft);
        foreach (['PT Acme Renamed', 'Jl. Baru 99, Surabaya', '999-NEW-ACCOUNT', 'NEWSWIFT', 'PT. Renamed Agency'] as $new) {
            $this->assertStringContainsString($new, $live);
        }
        $this->assertStringNotContainsString('Jl. Merdeka 1', $live);
    }

    public function test_a_void_version_still_prints_what_it_was_issued_with(): void
    {
        $sent = $this->sent();
        $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Wrong vessel'])->assertCreated();
        $this->client->update(['billing_address' => 'Jl. Baru 99, Surabaya']);

        $html = $this->html($sent);

        $this->assertStringContainsString('Jl. Merdeka 1, Jakarta', $html);
        $this->assertStringNotContainsString('Jl. Baru 99', $html);
    }

    /* ── void, draft, sent ─────────────────────────────────────────────────── */

    public function test_a_void_version_says_void_with_its_reason(): void
    {
        $sent = $this->sent();
        $this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'Wrong vessel'])->assertCreated();

        $html = $this->html($sent);

        $this->assertStringContainsString('VOID', $html);
        $this->assertStringContainsString('VOID: Wrong vessel', $html);
        $this->assertStringNotContainsString('DRAFT', $html);
        $this->assertStringContainsString('position: fixed', $html, 'the watermark is fixed, so dompdf repeats it on every page');
    }

    public function test_a_draft_says_draft_and_not_issued(): void
    {
        $draft = Invoice::findOrFail($this->postDraft($this->jo, [$this->billLine($this->readyItem($this->jo, '10.00'))])->assertCreated()->json('data.id'));

        $html = $this->html($draft);

        $this->assertStringContainsString('DRAFT', $html);
        $this->assertStringContainsString('Not issued', $html);
        $this->assertStringNotContainsString('VOID', $html);
        $this->assertStringContainsString('Draft', $html, 'where the number would be');
    }

    public function test_a_revision_draft_shows_its_number_and_the_draft_mark(): void
    {
        $sent = $this->sent();
        $revision = Invoice::findOrFail($this->postJson("/api/v1/invoices/{$sent->id}/revise", ['reason' => 'x'])->assertCreated()->json('data.id'));

        $html = $this->html($revision);

        $this->assertStringContainsString('0001/AST.INV/XI/2026', $html);
        $this->assertStringContainsString('DRAFT', $html);
    }

    public function test_a_sent_and_a_paid_invoice_carry_neither_mark(): void
    {
        $sent = $this->sent();
        $this->assertStringNotContainsString('VOID', $this->html($sent));
        $this->assertStringNotContainsString('DRAFT', $this->html($sent));
        $this->assertStringNotContainsString('class="mark"', $this->html($sent));

        $this->postJson("/api/v1/invoices/{$sent->id}/mark-paid")->assertOk();

        $this->assertStringNotContainsString('VOID', $this->html($sent));
        $this->assertStringNotContainsString('DRAFT', $this->html($sent));
    }

    public function test_a_draft_without_a_bank_account_says_so(): void
    {
        BankAccount::query()->delete();
        $draft = Invoice::findOrFail($this->postDraft($this->jo, [])->assertCreated()->json('data.id'));

        $this->assertStringContainsString('No bank account yet', $this->html($draft));
    }

    /* ── nothing the client must not see ───────────────────────────────────── */

    public function test_no_cost_category_or_item_id_is_printed(): void
    {
        $item = $this->costedItem($this->jo, '9000.00', '7654.32', 'Hidden Category Name', ['description' => 'Visible description']);
        $sent = $this->sentInvoice($this->jo, [$this->billLine($item)], ['invoiceDate' => '2026-11-05']);
        $draft = Invoice::findOrFail($this->postDraft($this->jo, [$this->billLine($this->costedItem($this->jo, '10.00', '7654.32', 'Hidden Category Name'))])->assertCreated()->json('data.id'));

        $this->assertStringContainsString('9,000.00', $this->html($sent), 'the amount to pay is there; the cost behind it is not');

        foreach ([$sent, $draft] as $invoice) {
            $html = $this->html($invoice);
            $withoutStaticFooter = explode('Additional Information :', $html)[0];

            $this->assertStringNotContainsString('7654.32', $html);
            $this->assertStringNotContainsString('7,654.32', $html);
            $this->assertStringNotContainsString('cost', strtolower($withoutStaticFooter), 'no cost word outside static AST Additional Information boilerplate');
            $this->assertStringNotContainsString('Hidden Category Name', $html);
            $this->assertStringNotContainsString($item->id, $html);
            $this->assertStringNotContainsString($invoice->lines->first()->id, $html);
        }
    }

    /* ── the lines ─────────────────────────────────────────────────────────── */

    public function test_four_column_lines_include_service_date_and_blank_on_discounts(): void
    {
        $fixed = $this->readyItem($this->jo, '2469.00', ['description' => 'Fixed', 'qty' => '2.000', 'unit_price' => '1234.50', 'service_date' => '2026-10-15']);
        $term = $this->readyItem($this->jo, '777.00', ['description' => 'Term', 'qty' => '1.000', 'unit_price' => '777.00', 'service_date' => '2026-10-20']);

        $sent = $this->sentInvoice($this->jo, [
            $this->billLine($fixed),
            ['jobOrderItemId' => $term->id, 'percent' => 50],
            ['description' => 'Goodwill', 'amount' => '-10.00'],
        ], ['invoiceDate' => '2026-11-05']);

        $lines = collect(app(InvoicePdf::class)->data($sent->fresh())['lines'])->keyBy('description');

        $this->assertSame(['no' => 1, 'date' => '15.10.2026', 'description' => 'Fixed', 'amount' => '2,469.00'], $lines['Fixed']);
        $this->assertSame(['no' => 2, 'date' => '20.10.2026', 'description' => 'Term (50%)', 'amount' => '388.50'], $lines['Term (50%)']);
        $this->assertSame(['no' => 3, 'date' => '', 'description' => 'Goodwill', 'amount' => '-10.00'], $lines['Goodwill']);

        $html = $this->html($sent);
        $this->assertStringContainsString('15.10.2026', $html);
        $this->assertStringContainsString('20.10.2026', $html);
        $this->assertStringNotContainsString('Unit price', $html);
    }

    public function test_the_lines_keep_the_order_they_were_entered_in(): void
    {
        $sent = $this->sentInvoice($this->jo, [
            $this->billLine($this->readyItem($this->jo, '10.00', ['description' => 'Third'])),
            ['description' => 'First discount', 'amount' => '-1.00'],
            $this->billLine($this->readyItem($this->jo, '20.00', ['description' => 'Second item'])),
        ], ['invoiceDate' => '2026-11-05']);

        $this->assertSame(['Third', 'First discount', 'Second item'], array_column(app(InvoicePdf::class)->data($sent->fresh())['lines'], 'description'));
    }

    /* ── size ──────────────────────────────────────────────────────────────── */

    public function test_the_largest_real_invoice_renders_within_reach_of_the_container(): void
    {
        $lines = [];

        for ($i = 1; $i <= 429; $i++) {
            $lines[] = $this->billLine($this->readyItem($this->jo, '10.00', ['description' => "Crew change service {$i}"]));
        }

        $sent = $this->sent($lines);
        $this->withoutExceptionHandling();

        $response = $this->get("/api/v1/invoices/{$sent->id}/pdf")->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertLessThan(400_000, strlen($response->getContent()), 'font subsetting is on: without it the file is about 900 KB');
    }
}

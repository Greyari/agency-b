<?php

namespace Tests\Feature;

use App\Support\SampleInvoiceReader;
use Tests\TestCase;

/**
 * Reads the real PT. AST invoice workbooks. They hold personal data and are never
 * committed, so this test runs only where they sit next to the repo (AGENCY_SAMPLE_DIR,
 * default ../sample-invoice) and is skipped everywhere else, CI included.
 */
class SampleInvoiceReaderTest extends TestCase
{
    private function sample(string $file): string
    {
        $dir = env('AGENCY_SAMPLE_DIR', base_path('../sample-invoice'));
        $path = $dir.DIRECTORY_SEPARATOR.$file;

        if (! is_file($path)) {
            $this->markTestSkipped("Sample workbook not present: {$path}");
        }

        return $path;
    }

    /**
     * @param  list<array{description: string, amount: float}>  $lines
     */
    private function total(array $lines): string
    {
        return number_format(array_sum(array_map(fn ($l) => round($l['amount'], 2), $lines)), 2, '.', '');
    }

    public function test_macdow_5_reads_to_the_excel_total(): void
    {
        $invoice = (new SampleInvoiceReader)->read($this->sample('0376-AST.INV.V.2026 - MACDOW 5.xlsx'), 'Sheet1 (2)');

        $this->assertCount(21, $invoice['lines']);
        $this->assertSame('290640220.00', $this->total($invoice['lines']));
        $this->assertSame('IDR', $invoice['currency']);
        $this->assertSame('2026-05-06', $invoice['invoice_date']);
        $this->assertNull($invoice['invoice_number']);
        $this->assertSame('TB 1000-07 / Macdow 5', $invoice['vessel']);
        $this->assertSame('PT. McConnell Dowell Services', $invoice['client']['name']);
        $this->assertSame('Account Department', $invoice['client']['contact_name']);
        $this->assertStringStartsWith('Tel. +62 778 391 989', $invoice['client']['contact_phone']);
        $this->assertStringStartsWith('[07.04.2026] Portdues MACDOW 5', $invoice['lines'][0]['description']);
    }

    public function test_taha_assafa_reads_to_the_excel_total(): void
    {
        $invoice = (new SampleInvoiceReader)->read($this->sample('0354.AST.INV.IV.2026 - TAHA ASSAFA.xlsx'), 'Sheet1 (2)');

        $this->assertCount(429, $invoice['lines']);
        $this->assertSame('69539.66', $this->total($invoice['lines']));
        $this->assertSame('USD', $invoice['currency']);
        $this->assertSame('2026-05-12', $invoice['invoice_date']);
        $this->assertSame('0354/AST.INV/V/2026', $invoice['invoice_number']);
        $this->assertSame('MV TAHA ASSAFA', $invoice['vessel']);
        $this->assertSame('JASA MERIN (MALAYSIA) SDN BHD', $invoice['client']['name']);
    }

    public function test_the_yew_choon_template_sheet_reads_to_its_total(): void
    {
        // Not imported (owner decision: no invoice number), but the reader must still add up.
        $invoice = (new SampleInvoiceReader)->read($this->sample('0354.AST.INV.IV.2026 - TAHA ASSAFA.xlsx'), 'Sheet1');

        $this->assertCount(12, $invoice['lines']);
        $this->assertSame('4588.11', $this->total($invoice['lines']));
        $this->assertSame('USD', $invoice['currency']);
    }
}

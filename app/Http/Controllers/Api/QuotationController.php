<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\QuotationPdf;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * ============================================================================
 * Class QuotationController
 * ============================================================================
 * Deskripsi: Controller modul General Quotation resmi PT. AST
 *            (`GET /api/v1/quotation/preview` dan `GET /api/v1/quotation/pdf`).
 *            Menyajikan ringkasan tarif katalog aktif, tabel 8 tingkat BP Batam
 *            Escort Tug, syarat pembayaran 50%/50%, dan kontak resmi perusahaan.
 * ============================================================================
 */
class QuotationController extends Controller
{
    private const DATE = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    public function __construct(private readonly QuotationPdf $quotation) {}

    /**
     * Mengembalikan struktur JSON General Quotation dari katalog layanan & tarif aktif.
     * `GET /api/v1/quotation/preview?currency=USD&clientId=&date=`.
     */
    public function preview(Request $request): JsonResponse
    {
        $filters = $this->validatedFilters($request);

        return response()->json([
            'data' => $this->quotation->data(
                $filters['currency'] ?? 'USD',
                $filters['clientId'] ?? null,
                $filters['date'] ?? null,
            ),
        ]);
    }

    /**
     * Mengunduh dokumen PDF resmi `GENERAL QUOTATION` PT. AST.
     * `GET /api/v1/quotation/pdf?currency=USD&clientId=&date=`.
     */
    public function pdf(Request $request): Response
    {
        $filters = $this->validatedFilters($request);
        $currency = $filters['currency'] ?? 'USD';

        Audit::record(
            Audit::EXPORT,
            'quotation.pdf_downloaded',
            'Downloaded General Quotation PDF',
            null,
            ['currency' => $currency, 'client_id' => $filters['clientId'] ?? null],
            $request->user(),
        );

        return $this->quotation->download(
            $currency,
            $filters['clientId'] ?? null,
            $filters['date'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'currency' => ['nullable', Rule::in(Invoice::CURRENCIES)],
            'clientId' => ['bail', 'nullable', 'uuid', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'date' => self::DATE,
        ]);
    }
}

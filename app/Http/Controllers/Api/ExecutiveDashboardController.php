<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Services\ReportQueries;
use App\Support\Money;
use App\Support\SqlDate;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * Class ExecutiveDashboardController
 * ============================================================================
 * Deskripsi: Controller dashboard eksekutif (`GET /api/v1/dashboard/executive`,
 *            dijaga oleh `reports.view`). Mengembalikan jumlah job order aktif,
 *            invoice belum dibayar, serta tren `profitPerMonth` per mata uang
 *            hanya jika pemanggil memiliki kapabilitas `costs.view`.
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. Hitung jumlah job order aktif (`enquiry`, `ongoing`) dan invoice `sent`.
 * 2. Jika `canSeeCosts()` bernilai true, agregasikan revenue (tanggal invoice)
 *    dikurangi cost (tanggal layanan) per bulan & mata uang melalui `ReportQueries`.
 * ============================================================================
 */
class ExecutiveDashboardController extends Controller
{
    use ChecksCostVisibility;

    /**
     * Inisialisasi controller dengan penyedia query laporan dasar.
     *
     * @param  ReportQueries  $queries  Query dasar revenue dan cost konsisten
     */
    public function __construct(private readonly ReportQueries $queries) {}

    // ============================================================================
    // 1. ENDPOINT DASHBOARD EKSEKUTIF (HTTP HANDLER)
    // ============================================================================

    /**
     * Mengembalikan KPI ringkas eksekutif beserta `profitPerMonth` jika diizinkan.
     * `profitPerMonth` is left out altogether (not nulled) for a role that may read
     * reports but not costs, so sensitive margin data never reaches the JSON.
     *
     * @param  Request  $request  Payload HTTP masuk
     * @return JsonResponse Payload KPI eksekutif
     */
    public function index(Request $request): JsonResponse
    {
        $body = [
            'activeJobOrders' => JobOrder::whereIn('status', ['enquiry', 'ongoing'])->count(),
            'unpaidInvoices' => Invoice::where('type', '<>', 'proforma')->where('status', 'sent')->count(),
        ];

        if ($this->canSeeCosts($request)) {
            $body['profitPerMonth'] = $this->profitPerMonth();
        }

        return response()->json($body);
    }

    // ============================================================================
    // 2. HELPER AGREGASI PROFIT BULANAN (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Menghitung selisih revenue (per tanggal invoice) dan cost (per tanggal layanan)
     * untuk setiap kombinasi bulan (`YYYY-MM`) dan mata uang.
     *
     * @return list<array{month: string, currency: string, profit: string}>
     */
    private function profitPerMonth(): array
    {
        // [Tahap 1] Agregasi revenue dan cost per bulan & mata uang memakai ekspresi tanggal lintas-DB
        $revenueMonth = SqlDate::yearMonth('invoices.invoice_date');
        $costMonth = SqlDate::yearMonth('job_order_items.service_date');

        $revenue = $this->queries->revenueLines(null, null)
            ->selectRaw("{$revenueMonth} as month")
            ->selectRaw('invoices.currency')
            ->selectRaw('COALESCE(SUM(invoice_lines.amount), 0) as total')
            ->groupByRaw("{$revenueMonth}, invoices.currency")
            ->get();

        $cost = $this->queries->costItems(null, null)
            ->selectRaw("{$costMonth} as month")
            ->selectRaw('job_orders.currency')
            ->selectRaw('COALESCE(SUM(job_order_items.cost), 0) as total')
            ->groupByRaw("{$costMonth}, job_orders.currency")
            ->get();

        // [Tahap 2] Gabungkan revenue (+) dan cost (-) per pasangan bulan|mata uang memakai BigDecimal
        /** @var array<string, array{month: string, currency: string, profit: BigDecimal}> $months */
        $months = [];

        foreach ([[$revenue, 1], [$cost, -1]] as [$rows, $sign]) {
            foreach ($rows as $row) {
                $key = $row->month.'|'.$row->currency;
                $months[$key] ??= ['month' => $row->month, 'currency' => $row->currency, 'profit' => BigDecimal::zero()];

                $amount = Money::of($row->total);
                $months[$key]['profit'] = $sign === 1 ? $months[$key]['profit']->plus($amount) : $months[$key]['profit']->minus($amount);
            }
        }

        // [Tahap 3] Urutkan kronologis dan format output dua desimal
        uasort($months, fn (array $a, array $b) => [$a['month'], $a['currency']] <=> [$b['month'], $b['currency']]);

        return array_values(array_map(fn (array $row) => [
            'month' => $row['month'],
            'currency' => $row['currency'],
            'profit' => Money::format($row['profit']),
        ], $months));
    }
}

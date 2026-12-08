<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ChecksCostVisibility;
use App\Http\Controllers\Controller;
use App\Services\ReportQueries;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * Class ReportController
 * ============================================================================
 * Deskripsi: Controller laporan keuangan (spec §5.4): laporan pendapatan
 *            (`GET /reports/revenue`) dan laporan profit per kategori
 *            (`GET /reports/profit`). Seluruh angka selalu dipisahkan per mata
 *            uang (`USD`, `SGD`, `IDR`) tanpa konversi FX dan diformat menjadi
 *            string dua desimal via `Money` agar identik di PostgreSQL & SQLite.
 *
 * ALUR KERJA (REPORTING FLOW):
 * 1. `revenue()` : Agregasi `invoiced`, `outstanding` (`sent`), dan `paid` per
 *                  mata uang dan per klien (`owner_id` job order).
 * 2. `profit()`  : Agregasi pendapatan per kategori + mata uang; hanya menyertakan
 *                  `total_cost` & `profit` (serta kategori berbiaya tanpa revenue)
 *                  apabila pemanggil memegang `costs.view`.
 * ============================================================================
 */
class ReportController extends Controller
{
    use ChecksCostVisibility;

    // ============================================================================
    // 1. KONSTANTA VALIDASI & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Rentang tanggal valid yang dapat disimpan PostgreSQL (menghindari tahun 0 / 22008). */
    private const DATE = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    /**
     * Inisialisasi controller laporan dengan query builder konsisten.
     *
     * @param  ReportQueries  $queries  Layanan query dasar revenue & cost
     */
    public function __construct(private readonly ReportQueries $queries) {}

    // ============================================================================
    // 2. ENDPOINT LAPORAN PENDAPATAN & PROFIT (HTTP HANDLERS)
    // ============================================================================

    /**
     * Mengembalikan buku besar pendapatan per mata uang dan per klien.
     * `GET /api/v1/reports/revenue?from&to&clientId`.
     *
     * @param  Request  $request  Filter tanggal & UUID klien opsional
     * @return JsonResponse Respons JSON `{ byCurrency, byClient }`
     */
    public function revenue(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi filter tanggal dan clientId
        $filters = $request->validate(['from' => self::DATE, 'to' => self::DATE, 'clientId' => ['nullable', 'uuid']]);
        $base = fn () => $this->queries->revenueLines($filters['from'] ?? null, $filters['to'] ?? null, $filters['clientId'] ?? null);

        // FILTER runs on SQLite 3.30+ and PostgreSQL. GROUP BY names the expression, never an alias.
        $sums = 'COALESCE(SUM(invoice_lines.amount), 0) as invoiced, '
            ."COALESCE(SUM(invoice_lines.amount) FILTER (WHERE invoices.status = 'sent'), 0) as outstanding, "
            ."COALESCE(SUM(invoice_lines.amount) FILTER (WHERE invoices.status = 'paid'), 0) as paid";

        // [Tahap 2] Hitung agregasi ringkasan per mata uang
        $byCurrency = $base()
            ->selectRaw('invoices.currency')
            ->selectRaw('COUNT(DISTINCT invoices.id) as invoices')
            ->selectRaw($sums)
            ->groupBy('invoices.currency')
            ->orderBy('invoices.currency')
            ->get();

        // [Tahap 3] Hitung agregasi per klien & mata uang (mengikuti owner_id job order)
        $client = "COALESCE(clients.name, job_orders.owner_name, '—')";

        $byClient = $base()
            ->leftJoin('clients', 'clients.id', '=', 'job_orders.owner_id')
            ->selectRaw("{$client} as client")
            ->selectRaw('invoices.currency')
            ->selectRaw($sums)
            ->groupByRaw("{$client}, invoices.currency")
            ->orderByRaw($client)
            ->orderBy('invoices.currency')
            ->get();

        return response()->json([
            'byCurrency' => $byCurrency->map(fn ($row) => [
                'currency' => $row->currency,
                'invoices' => (int) $row->invoices,
                'invoiced' => $this->money($row->invoiced),
                'outstanding' => $this->money($row->outstanding),
                'paid' => $this->money($row->paid),
            ])->all(),
            'byClient' => $byClient->map(fn ($row) => [
                'client' => $row->client,
                'currency' => $row->currency,
                'invoiced' => $this->money($row->invoiced),
                'outstanding' => $this->money($row->outstanding),
                'paid' => $this->money($row->paid),
            ])->all(),
        ]);
    }

    /**
     * Mengembalikan laporan profit per kategori dan mata uang (revenue invoice vs cost item).
     * Baris diskon ditandai `is_discount = true` dan diurutkan setelah seluruh kategori.
     * `GET /api/v1/reports/profit?from&to`.
     *
     * @param  Request  $request  Filter tanggal `from` & `to` opsional
     * @return JsonResponse Respons JSON `{ data: [...] }`
     */
    public function profit(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi filter tanggal dan periksa hak lihat biaya (`costs.view`)
        $filters = $request->validate(['from' => self::DATE, 'to' => self::DATE]);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $withCosts = $this->canSeeCosts($request);

        /** @var array<string, array{category: string, is_discount: bool, currency: string, amount: BigDecimal, cost: BigDecimal}> $rows */
        $rows = [];

        // [Tahap 2] Agregasi pendapatan dari baris invoice terbit per kategori & mata uang
        $revenue = $this->queries->revenueLines($from, $to)
            ->leftJoin('invoice_line_categories', 'invoice_line_categories.id', '=', 'invoice_lines.category_id')
            ->selectRaw('invoice_lines.category_id, invoice_line_categories.name as category_name, invoices.currency, COALESCE(SUM(invoice_lines.amount), 0) as total')
            ->groupBy('invoice_lines.category_id', 'invoice_line_categories.name', 'invoices.currency')
            ->get();

        foreach ($revenue as $row) {
            $rows[$this->key($row)] = $this->row($row, Money::of($row->total), BigDecimal::zero());
        }

        // [Tahap 3] Tambahkan biaya item job sheet hanya bila pengguna memegang costs.view
        if ($withCosts) {
            $costs = $this->queries->costItems($from, $to)
                ->selectRaw('job_order_items.category_id, invoice_line_categories.name as category_name, job_orders.currency, COALESCE(SUM(job_order_items.cost), 0) as total')
                ->groupBy('job_order_items.category_id', 'invoice_line_categories.name', 'job_orders.currency')
                ->get();

            foreach ($costs as $row) {
                $key = $this->key($row);
                $rows[$key] ??= $this->row($row, BigDecimal::zero(), BigDecimal::zero());
                $rows[$key]['cost'] = $rows[$key]['cost']->plus(Money::of($row->total));
            }
        }

        // [Tahap 4] Urutkan kategori (diskon di akhir) dan format respons presisi desimal
        // Categories by name, then currency; the discount rows after all of them.
        uasort($rows, fn (array $a, array $b) => [$a['is_discount'], mb_strtolower($a['category']), $a['category'], $a['currency']]
            <=> [$b['is_discount'], mb_strtolower($b['category']), $b['category'], $b['currency']]);

        return response()->json(['data' => array_values(array_map(function (array $row) use ($withCosts) {
            $out = [
                'category' => $row['category'],
                'is_discount' => $row['is_discount'],
                'currency' => $row['currency'],
                'total_amount' => Money::format($row['amount']),
            ];

            if ($withCosts) {
                $out['total_cost'] = Money::format($row['cost']);
                $out['profit'] = Money::format($row['amount']->minus($row['cost']));
            }

            return $out;
        }, $rows))]);
    }

    // ============================================================================
    // 3. HELPER PENGELOMPOKAN & FORMAT MONETER (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Membentuk kunci unik komposit kategori/diskon dan mata uang.
     *
     * @param  object  $row  Baris agregasi SQL
     * @return string Kunci peta kategori|mata uang
     */
    private function key(object $row): string
    {
        return ($row->category_id ?? 'discount').'|'.$row->currency;
    }

    /**
     * Menginisialisasi struktur baris akumulasi laporan profit.
     *
     * @param  object  $row  Baris agregasi SQL
     * @param  BigDecimal  $amount  Nilai revenue awal
     * @param  BigDecimal  $cost  Nilai cost awal
     * @return array{category: string, is_discount: bool, currency: string, amount: BigDecimal, cost: BigDecimal}
     */
    private function row(object $row, BigDecimal $amount, BigDecimal $cost): array
    {
        return [
            'category' => $row->category_id === null ? 'Discount' : (string) $row->category_name,
            'is_discount' => $row->category_id === null,
            'currency' => $row->currency,
            'amount' => $amount,
            'cost' => $cost,
        ];
    }

    /**
     * Memformat angka agregasi SQL menjadi string desimal standar dua digit.
     *
     * @param  mixed  $value  Nilai numerik mentah dari driver DB
     * @return string String dua desimal
     */
    private function money(mixed $value): string
    {
        return Money::format(Money::of($value));
    }
}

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
 * Finance reporting (spec §5.4). Money is ALWAYS grouped per currency: USD, SGD and IDR are never summed together (there
 * is no FX table; that is a deliberate deferral). Every amount leaves as a two-decimal string, on SQLite and PostgreSQL
 * alike: PostgreSQL returns a SUM as a numeric string and SQLite as a float, so nothing is sent as the database gave it.
 */
class ReportController extends Controller
{
    use ChecksCostVisibility;

    /** A date window PostgreSQL can store: it has no year 0 (22008), and SQLite would accept anything. */
    private const DATE = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];

    public function __construct(private readonly ReportQueries $queries) {}

    /**
     * GET /api/v1/reports/revenue?from&to&clientId — per-currency ledger of what was invoiced, what is still outstanding
     * (`sent`) and what is paid, plus the same per client. The client is the job order's, so a client merge is followed.
     */
    public function revenue(Request $request): JsonResponse
    {
        $filters = $request->validate(['from' => self::DATE, 'to' => self::DATE, 'clientId' => ['nullable', 'uuid']]);
        $base = fn () => $this->queries->revenueLines($filters['from'] ?? null, $filters['to'] ?? null, $filters['clientId'] ?? null);

        // FILTER runs on SQLite 3.30+ and PostgreSQL. GROUP BY names the expression, never an alias.
        $sums = 'COALESCE(SUM(invoice_lines.amount), 0) as invoiced, '
            ."COALESCE(SUM(invoice_lines.amount) FILTER (WHERE invoices.status = 'sent'), 0) as outstanding, "
            ."COALESCE(SUM(invoice_lines.amount) FILTER (WHERE invoices.status = 'paid'), 0) as paid";

        $byCurrency = $base()
            ->selectRaw('invoices.currency')
            ->selectRaw('COUNT(DISTINCT invoices.id) as invoices')
            ->selectRaw($sums)
            ->groupBy('invoices.currency')
            ->orderBy('invoices.currency')
            ->get();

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
     * GET /api/v1/reports/profit?from&to — per category and currency: revenue from the invoice lines, cost from the job sheet
     * items, profit the difference. Discount lines (no category) are one row per currency, flagged `is_discount`: the flag, not
     * the name, is what tells it from a real category called Discount.
     *
     * Without `costs.view` a row carries no cost and no profit, and a category that has cost but no revenue is not there at all.
     */
    public function profit(Request $request): JsonResponse
    {
        $filters = $request->validate(['from' => self::DATE, 'to' => self::DATE]);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $withCosts = $this->canSeeCosts($request);

        /** @var array<string, array{category: string, is_discount: bool, currency: string, amount: BigDecimal, cost: BigDecimal}> $rows */
        $rows = [];

        $revenue = $this->queries->revenueLines($from, $to)
            ->leftJoin('invoice_line_categories', 'invoice_line_categories.id', '=', 'invoice_lines.category_id')
            ->selectRaw('invoice_lines.category_id, invoice_line_categories.name as category_name, invoices.currency, COALESCE(SUM(invoice_lines.amount), 0) as total')
            ->groupBy('invoice_lines.category_id', 'invoice_line_categories.name', 'invoices.currency')
            ->get();

        foreach ($revenue as $row) {
            $rows[$this->key($row)] = $this->row($row, Money::of($row->total), BigDecimal::zero());
        }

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

    private function key(object $row): string
    {
        return ($row->category_id ?? 'discount').'|'.$row->currency;
    }

    /** @return array{category: string, is_discount: bool, currency: string, amount: BigDecimal, cost: BigDecimal} */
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

    private function money(mixed $value): string
    {
        return Money::format(Money::of($value));
    }
}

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

class ExecutiveDashboardController extends Controller
{
    use ChecksCostVisibility;

    public function __construct(private readonly ReportQueries $queries) {}

    /**
     * GET /api/v1/dashboard/executive
     *
     * `profitPerMonth` is left out altogether (not nulled) for a role that may read reports but not costs: the figure is
     * revenue minus cost, and a key the SPA merely hides is still in the response.
     */
    public function index(Request $request): JsonResponse
    {
        $body = [
            'activeJobOrders' => JobOrder::whereIn('status', ['enquiry', 'ongoing'])->count(),
            'unpaidInvoices' => Invoice::where('status', 'sent')->count(),
        ];

        if ($this->canSeeCosts($request)) {
            $body['profitPerMonth'] = $this->profitPerMonth();
        }

        return response()->json($body);
    }

    /**
     * Revenue by invoice date minus cost by service date, per month and currency. A month with cost only is there, and negative.
     *
     * @return list<array{month: string, currency: string, profit: string}>
     */
    private function profitPerMonth(): array
    {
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

        uasort($months, fn (array $a, array $b) => [$a['month'], $a['currency']] <=> [$b['month'], $b['currency']]);

        return array_values(array_map(fn (array $row) => [
            'month' => $row['month'],
            'currency' => $row['currency'],
            'profit' => Money::format($row['profit']),
        ], $months));
    }
}

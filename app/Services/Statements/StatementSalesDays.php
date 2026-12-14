<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\PosSale;
use App\Models\Store;
use App\Services\Reporting\SalesReportService;
use App\Support\Pos\BusinessDate;
use Illuminate\Support\Facades\DB;

/**
 * Section C: shop sales per Lagos trading day, and how each day was paid.
 *
 * The tender split is SalesReportService::dailyPayments() — the same rows the
 * Payment Methods report reads (split sales broken into their legs, change off
 * the cash once per sale) — so the statement and that report cannot disagree.
 * Every day of the period is listed, Sundays and quiet days as zero rows, so a
 * missing day is visible rather than silently absent.
 *
 * "Total" is what the customers were charged (the sale total, VAT included) on
 * sales that stand; voided sales are counted apart. Online orders are not shop
 * sales and are not in this table (the summary carries them).
 */
final class StatementSalesDays
{
    public function __construct(private readonly SalesReportService $reports) {}

    /**
     * @return array{days: list<array<string, mixed>>, totals: array<string, float|int>}
     */
    public function for(Store $store, StatementPeriod $period): array
    {
        $completedAt = 'COALESCE(completed_at, created_at)';
        $day = BusinessDate::sqlDate($completedAt);

        $counts = PosSale::query()
            ->where('vendor_id', $store->vendor_id)
            ->where('store_id', $store->id)
            ->whereBetween(DB::raw($completedAt), [$period->from, $period->to])
            ->groupBy(DB::raw($day))
            ->selectRaw($day.' as day')
            ->selectRaw("SUM(CASE WHEN status != 'voided' THEN 1 ELSE 0 END) as sales")
            ->selectRaw("SUM(CASE WHEN status != 'voided' THEN total ELSE 0 END) as total")
            ->selectRaw("SUM(CASE WHEN status = 'voided' THEN 1 ELSE 0 END) as voided")
            ->selectRaw("SUM(CASE WHEN status = 'voided' THEN total ELSE 0 END) as voided_total")
            ->toBase()
            ->get()
            ->keyBy('day');

        $payments = $this->reports
            ->dailyPayments($store->vendor_id, $period->from, $period->to, $store->id)
            ->keyBy('date');

        $days = [];

        foreach ($period->days() as $date) {
            $count = $counts->get($date);
            $paid = $payments->get($date);

            $days[] = [
                'date' => $date,
                'weekday' => \Carbon\CarbonImmutable::parse($date)->format('D'),
                'sales' => (int) ($count->sales ?? 0),
                'total' => round((float) ($count->total ?? 0), 2),
                'cash' => round((float) ($paid['sales']['cash'] ?? 0), 2),
                'bank_transfer' => round((float) ($paid['sales']['bank_transfer'] ?? 0), 2),
                'card' => round((float) ($paid['sales']['card'] ?? 0), 2),
                'debt' => round((float) ($paid['sales']['debt'] ?? 0), 2),
                'debt_repaid' => round((float) ($paid['repayments'] ?? 0), 2),
                'refunds' => round((float) ($paid['refunds'] ?? 0), 2),
                'voided' => (int) ($count->voided ?? 0),
                'voided_total' => round((float) ($count->voided_total ?? 0), 2),
            ];
        }

        $totals = [];

        foreach (['sales', 'total', 'cash', 'bank_transfer', 'card', 'debt', 'debt_repaid', 'refunds', 'voided', 'voided_total'] as $key) {
            $sum = array_sum(array_column($days, $key));
            $totals[$key] = is_int($sum) ? $sum : round((float) $sum, 2);
        }

        $totals['trading_days'] = count(array_filter($days, fn ($day) => $day['sales'] > 0));

        return ['days' => $days, 'totals' => $totals];
    }
}

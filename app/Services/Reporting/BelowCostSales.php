<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Shop sale lines that earned less than nothing in a period: sold at or below
 * what the goods cost (line_profit < 0, as SaleLineCosting saved it).
 *
 * Usually a wrong unit picked at the till or a pack priced under the cost of
 * its pieces. Read by the dashboard card and the daily WhatsApp summary, so
 * the owner hears about it the same day rather than weeks later in a report.
 * Lines with no cost are not here: they have no profit to be below.
 */
final class BelowCostSales
{
    /**
     * @param  list<int>|null  $storeIds  only sales made at these branches
     * @return array{lines: int, loss: float, products: list<array{name: string, unit: string, lines: int, loss: float}>}
     */
    public static function between(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?array $storeIds = null, int $top = 3): array
    {
        $rows = DB::table('pos_sale_items as i')
            ->join('pos_sales as s', 's.id', '=', 'i.pos_sale_id')
            ->where('s.vendor_id', $vendorId)
            ->where('s.status', '!=', 'voided')
            ->whereBetween(DB::raw('COALESCE(s.completed_at, s.created_at)'), [$from, $to])
            ->when($storeIds !== null, fn ($q) => $q->whereIn('s.store_id', $storeIds ?: [0]))
            ->whereNotNull('i.line_profit')
            ->where('i.line_profit', '<', 0)
            ->groupBy('i.product_id', 'i.product_name', 'i.unit_name')
            ->selectRaw("i.product_name as name, COALESCE(i.unit_name, '') as unit")
            ->selectRaw('COUNT(*) as line_count, SUM(i.line_profit) as profit')
            ->orderBy('profit')
            ->get();

        return [
            'lines' => (int) $rows->sum('line_count'),
            'loss' => round(-(float) $rows->sum('profit'), 2),
            'products' => $rows->take($top)->map(fn ($r) => [
                'name' => (string) $r->name,
                'unit' => (string) $r->unit,
                'lines' => (int) $r->line_count,
                'loss' => round(-(float) $r->profit, 2),
            ])->values()->all(),
        ];
    }
}

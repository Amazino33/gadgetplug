<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Support\Quantity;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a refund takes back: the money AND the cost of the goods.
 *
 * Returned goods go back on the shelf, so their cost must come off the cost of
 * sales too — otherwise a ₦50,000 refund knocks ₦50,000 off profit instead of
 * the few thousand those goods actually earned, and a sale fixed by "refund
 * and ring again" has its cost counted twice.
 *
 * The cost is taken back at the rate the original sale line saved (line_cost ÷
 * quantity), never at today's cost price, so a sale and its return net to
 * exactly zero. A return whose original line has no cost takes back money
 * only, and is reported as a no-cost refund, just as that line was a no-cost
 * sale.
 *
 * A refund counts on the day it happened, not the day of the sale it reverses,
 * so a day that has already been read never changes underneath anybody.
 */
final class PosReturnCosts
{
    /** Returns made in a period, optionally only those against one branch's sales. */
    public static function query(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): Builder
    {
        return PosReturn::query()
            ->where('pos_returns.vendor_id', $vendorId)
            ->whereBetween('pos_returns.created_at', [$from, $to])
            // A return has no branch of its own: it belongs to the branch that
            // made the sale being reversed.
            ->when($storeId, fn ($q) => $q->whereIn(
                'pos_returns.original_sale_id',
                PosSale::query()->select('id')->where('store_id', $storeId),
            ));
    }

    /**
     * @return array{refund: float, costed_refund: float, cost: float, profit: float, no_cost_refund: float}
     */
    public static function totals(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): array
    {
        return self::sum(self::forReturns(self::query($vendorId, $from, $to, $storeId)->get()));
    }

    /**
     * Per return: its money, the cost it takes back and the profit it removes,
     * line by line.
     *
     * @param  Collection<int, PosReturn>  $returns
     * @return Collection<int, array{return: PosReturn, refund: float, costed_refund: float, cost: float, profit: float, no_cost_refund: float, lines: list<array{product_id: int, quantity: int|float, refund: float, cost: ?float}>}>
     */
    public static function forReturns(Collection $returns): Collection
    {
        if ($returns->isEmpty()) {
            return collect();
        }

        // Cost per base unit each original sale booked, per product. Only the
        // costed lines count; a product the sale had no cost for has no rate.
        $rates = PosSaleItem::query()
            ->whereIn('pos_sale_id', $returns->pluck('original_sale_id')->filter()->unique()->values())
            ->whereNotNull('line_cost')
            ->groupBy('pos_sale_id', 'product_id')
            ->selectRaw('pos_sale_id, product_id, SUM(line_cost) as cost, SUM(quantity) as qty')
            ->get()
            ->keyBy(fn ($row) => $row->pos_sale_id.':'.$row->product_id);

        return $returns->map(function (PosReturn $return) use ($rates) {
            $lines = [];
            $lineMoney = 0.0;
            $cost = 0.0;
            $noCost = 0.0;

            foreach ((array) ($return->return_items ?? []) as $line) {
                $quantity = Quantity::of($line['quantity'] ?? 0);
                $money = isset($line['total'])
                    ? (float) $line['total']
                    : round((float) ($line['unit_price'] ?? 0) * $quantity, 2);

                $rate = $rates->get($return->original_sale_id.':'.($line['product_id'] ?? 0));
                $rateQty = $rate ? Quantity::of($rate->qty) : 0;
                $lineCost = $rateQty > 0 ? round($quantity * (float) $rate->cost / $rateQty, 2) : null;

                $lineMoney += $money;

                if ($lineCost === null) {
                    $noCost += $money;
                } else {
                    $cost += $lineCost;
                }

                $lines[] = [
                    'product_id' => (int) ($line['product_id'] ?? 0),
                    'quantity'   => $quantity,
                    'refund'     => round($money, 2),
                    'cost'       => $lineCost,
                ];
            }

            // refund_amount is what actually went back to the customer; the
            // lines are only used to split it into costed and no-cost money.
            $refund = $return->refund_amount !== null ? (float) $return->refund_amount : $lineMoney;
            $costedRefund = max(0.0, $refund - $noCost);

            return [
                'return'         => $return,
                'refund'         => round($refund, 2),
                'costed_refund'  => round($costedRefund, 2),
                'cost'           => round($cost, 2),
                'profit'         => round($costedRefund - $cost, 2),
                'no_cost_refund' => round($noCost, 2),
                'lines'          => $lines,
            ];
        });
    }

    /**
     * @param  Collection<int, array{refund: float, costed_refund: float, cost: float, profit: float, no_cost_refund: float}>  $rows
     * @return array{refund: float, costed_refund: float, cost: float, profit: float, no_cost_refund: float}
     */
    public static function sum(Collection $rows): array
    {
        return [
            'refund'         => round((float) $rows->sum('refund'), 2),
            'costed_refund'  => round((float) $rows->sum('costed_refund'), 2),
            'cost'           => round((float) $rows->sum('cost'), 2),
            'profit'         => round((float) $rows->sum('profit'), 2),
            'no_cost_refund' => round((float) $rows->sum('no_cost_refund'), 2),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Support\Quantity;
use Illuminate\Support\Collection;

/**
 * The one place a sold line's money, cost and profit are worked out.
 *
 * Called by every path that saves a sale (the till, offline sync, a picker's
 * settlement) once its lines and stock movements are written, and by
 * sales:backfill-cost for lines saved before these columns existed. Every
 * report then reads net_total / line_cost / line_profit instead of doing its
 * own sums, so no two screens can disagree about what a sale earned.
 *
 * Units: quantity is in base units (a crate of 12 is 12) and unit_cost is the
 * cost of one base unit, so quantity × unit_cost is the line's cost whatever
 * unit it was sold in — crate, half crate, piece, or a half of any of them.
 */
final class SaleLineCosting
{
    public const SOURCE_SALE_TIME = 'sale_time';

    public const SOURCE_HISTORY = 'backfilled_history';

    public const SOURCE_CURRENT = 'backfilled_current';

    /**
     * A cost that means something, or null. Zero is "nobody entered a cost",
     * not "these goods were free" — counting it would show 100% profit.
     */
    public static function knownCost(mixed $cost): ?float
    {
        if ($cost === null || $cost === '' || ! is_numeric($cost)) {
            return null;
        }

        return (float) $cost > 0 ? round((float) $cost, 2) : null;
    }

    /**
     * Fill net_total, line_cost, line_profit and cost_source on every line of
     * a sale that was just saved, using the unit_cost each line already holds.
     */
    public static function stamp(PosSale $sale): void
    {
        $items = PosSaleItem::query()->where('pos_sale_id', $sale->id)->orderBy('id')->get();
        $nets  = self::netTotals($sale, $items);

        foreach ($items as $item) {
            $cost = self::knownCost($item->unit_cost);

            $item->forceFill([
                // A zero cost is saved as "no cost", as the report shows it.
                'unit_cost' => $cost,
                ...self::figures($nets[$item->id], $cost, $item->quantity, $cost !== null ? self::SOURCE_SALE_TIME : null),
            ])->saveQuietly();
        }
    }

    /**
     * net_total, line_cost, line_profit and cost_source for one line.
     *
     * @return array{net_total: float, line_cost: ?float, line_profit: ?float, cost_source: ?string}
     */
    public static function figures(float $netTotal, ?float $unitCost, int|float|string|null $quantity, ?string $source): array
    {
        $lineCost = $unitCost !== null ? round($unitCost * Quantity::of($quantity ?? 0), 2) : null;

        return [
            'net_total'   => round($netTotal, 2),
            'line_cost'   => $lineCost,
            'line_profit' => $lineCost !== null ? round($netTotal - $lineCost, 2) : null,
            'cost_source' => $lineCost !== null ? $source : null,
        ];
    }

    /**
     * Each line's money after its share of the whole-cart discount, keyed by
     * line id.
     *
     * The sale's own figure — subtotal − discount_amount, VAT excluded — is
     * spread across the lines in proportion to their totals, and the rounding
     * remainder lands on the biggest line, so the lines always add up to
     * exactly what the receipt says.
     *
     * @param  Collection<int, PosSaleItem>  $items
     * @return array<int, float>
     */
    public static function netTotals(PosSale $sale, Collection $items): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        $target = round((float) $sale->subtotal - (float) $sale->discount_amount, 2);
        $gross  = round((float) $items->sum(fn (PosSaleItem $i) => (float) $i->total), 2);

        // Nothing to apportion by: split evenly rather than divide by zero.
        $weights = $gross > 0
            ? $items->mapWithKeys(fn (PosSaleItem $i) => [$i->id => (float) $i->total / $gross])
            : $items->mapWithKeys(fn (PosSaleItem $i) => [$i->id => 1 / $items->count()]);

        // The common case — no cart discount and the lines match the
        // subtotal — needs no arithmetic at all.
        if (abs($target - $gross) < 0.005) {
            return $items->mapWithKeys(fn (PosSaleItem $i) => [$i->id => round((float) $i->total, 2)])->all();
        }

        $nets = $weights->map(fn (float $w) => round($target * $w, 2))->all();

        $remainder = round($target - array_sum($nets), 2);

        if ($remainder != 0.0) {
            $largest = $items->sortByDesc(fn (PosSaleItem $i) => (float) $i->total)->first()->id;
            $nets[$largest] = round($nets[$largest] + $remainder, 2);
        }

        return $nets;
    }
}

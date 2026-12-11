<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Procurement;
use App\Models\Product;
use App\Models\StockCostLayer;
use App\Models\Vendor;
use App\Services\Pos\SaleLineCosting;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fills net_total / line_cost / line_profit / cost_source on sale lines saved
 * before those columns existed, so old days read the same way new ones do.
 *
 * The cost for each line, best first:
 *   1. the delivery batches its units came from: the line's own cost_total,
 *      or — for sales synced from a till, which never wrote it onto the line
 *      — the cost_total on that sale's stock movement             → batch
 *   2. unit_cost × quantity, the product's cost when it sold        → fallback
 *   3. what the shop last paid for it on or before that day:
 *      the latest received purchase (its corrected cost if the delivery was
 *      corrected), else the latest cost batch on record   → backfilled_history
 *   4. the product's cost price today                       → backfilled_current
 * Nothing found: the line keeps no cost and reads "No cost" on the reports.
 * A batch cost of nothing for goods that left, or a line that sold past the
 * batches on record (cost_estimated), is not trusted as a batch cost.
 *
 * unit_cost and cost_total are never changed — they stay the record of what
 * the till and the stock movement saved. Only lines never stamped are touched, unless --retry-no-cost asks to
 * look again at lines that still have no cost.
 */
class BackfillSaleCostCommand extends Command
{
    protected $signature = 'sales:backfill-cost
        {--vendor= : Only this vendor id}
        {--from= : First sale day to include (YYYY-MM-DD, Lagos)}
        {--to= : Last sale day to include (YYYY-MM-DD, Lagos)}
        {--retry-no-cost : Also look again at lines that still have no cost}
        {--dry-run : Show what would be filled without saving}';

    protected $description = 'Work out the cost, net money and profit of sale lines saved before they were recorded';

    /** @var array<int, Collection<int, array{at: int, cost: float}>> */
    private array $purchaseCosts = [];

    /** @var array<int, Collection<int, array{at: int, cost: float}>> */
    private array $layerCosts = [];

    /** @var array<int, ?float> */
    private array $currentCosts = [];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $tz = config('reporting.timezone', 'Africa/Lagos');

        $from = $this->option('from') ? CarbonImmutable::parse($this->option('from'), $tz)->startOfDay()->utc() : null;
        $to = $this->option('to') ? CarbonImmutable::parse($this->option('to'), $tz)->endOfDay()->utc() : null;

        $lines = fn ($q) => $this->option('retry-no-cost')
            ? $q->where(fn ($w) => $w->whereNull('net_total')->orWhereNull('line_cost'))
            : $q->whereNull('net_total');

        $sales = PosSale::query()
            ->when($this->option('vendor'), fn ($q, $id) => $q->where('vendor_id', (int) $id))
            ->when($from, fn ($q) => $q->where(DB::raw('COALESCE(completed_at, created_at)'), '>=', $from))
            ->when($to, fn ($q) => $q->where(DB::raw('COALESCE(completed_at, created_at)'), '<=', $to))
            ->whereHas('items', $lines);

        $this->info(($dry ? '[dry run] ' : '').number_format((clone $sales)->count()).' sale(s) have lines to fill.');

        $totals = [];
        $samples = 0;

        $sales->chunkById(200, function ($chunk) use ($dry, $lines, &$totals, &$samples) {
            $chunk->load('items');
            $movements = $this->saleMovements($chunk);

            DB::transaction(function () use ($chunk, $dry, $lines, &$movements, &$totals, &$samples) {
                foreach ($chunk as $sale) {
                    $nets = SaleLineCosting::netTotals($sale, $sale->items->sortBy('id')->values());
                    $soldAt = $sale->completed_at ?? $sale->created_at;
                    $wanted = $lines(PosSaleItem::query()->where('pos_sale_id', $sale->id))->pluck('id')->flip();

                    foreach ($sale->items as $item) {
                        if (! $wanted->has($item->id)) {
                            continue;
                        }

                        [$cost, $source] = $this->bestCost($item, $sale, $soldAt, $movements);
                        $figures = SaleLineCosting::figures($nets[$item->id], $cost, $source);

                        $key = $sale->vendor_id.'|'.($figures['cost_source'] ?? 'no_cost');
                        $totals[$key] ??= ['vendor_id' => $sale->vendor_id, 'source' => $figures['cost_source'] ?? 'no cost', 'lines' => 0, 'sales' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
                        $totals[$key]['lines']++;
                        $totals[$key]['sales'] += $figures['net_total'];
                        $totals[$key]['cost'] += (float) ($figures['line_cost'] ?? 0);
                        $totals[$key]['profit'] += (float) ($figures['line_profit'] ?? 0);

                        if ($dry && $samples < 15 && $source !== SaleLineCosting::SOURCE_BATCH) {
                            $samples++;
                            $this->line(sprintf(
                                '  %s  %s × %s  net ₦%s  cost %s  (%s)',
                                $sale->reference,
                                $item->product_name,
                                $item->quantity,
                                number_format($figures['net_total'], 2),
                                $figures['line_cost'] === null ? 'none' : '₦'.number_format($figures['line_cost'], 2),
                                $figures['cost_source'] ?? 'no cost',
                            ));
                        }

                        if (! $dry) {
                            PosSaleItem::whereKey($item->id)->update($figures);
                        }
                    }
                }
            });
        });

        $this->printSummary($totals, $dry);

        return self::SUCCESS;
    }

    /**
     * What this line cost and where that figure came from.
     *
     * @param  array<string, list<array{qty: float, cost: float}>>  $movements
     * @return array{0: ?float, 1: ?string}
     */
    private function bestCost(PosSaleItem $item, PosSale $sale, CarbonInterface $soldAt, array &$movements): array
    {
        $attributes = $item->getAttributes();
        $estimated = (bool) ($attributes['cost_estimated'] ?? false);
        $qty = Quantity::of($attributes['quantity'] ?? 0);

        // 1. The batches, as recorded on the line…
        [$cost, $source] = SaleLineCosting::lineCost($attributes['cost_total'] ?? null, $estimated, null, $qty);

        if ($source === SaleLineCosting::SOURCE_BATCH) {
            return [$cost, $source];
        }

        // …or on the stock movement the sale made, matched by product and
        // quantity and used once, so two lines of the same product each get
        // their own.
        if (! $estimated) {
            $key = $sale->reference.'|'.$item->product_id;

            foreach ($movements[$key] ?? [] as $i => $movement) {
                if (abs($movement['qty'] - $qty) < 0.0005) {
                    unset($movements[$key][$i]);

                    return [round($movement['cost'], 2), SaleLineCosting::SOURCE_BATCH];
                }
            }
        }

        // 2. The product's cost when it sold.
        [$cost, $source] = SaleLineCosting::lineCost(null, true, $attributes['unit_cost'] ?? null, $qty);

        if ($cost !== null) {
            return [$cost, $source];
        }

        // 3 and 4. Per base unit, times the quantity.
        $at = $soldAt->getTimestamp();

        $history = $this->latestBefore($this->purchaseCostsFor($item->product_id), $at)
            ?? $this->latestBefore($this->layerCostsFor($item->product_id), $at);

        if ($history !== null) {
            return [round($history * $qty, 2), SaleLineCosting::SOURCE_HISTORY];
        }

        if (($current = $this->currentCostFor($item->product_id)) !== null) {
            return [round($current * $qty, 2), SaleLineCosting::SOURCE_CURRENT];
        }

        return [null, null];
    }

    /**
     * The batch cost each sale in this chunk took off the shelf, from its
     * stock movements, keyed "reference|product". Only movements whose cost is
     * a real figure (above nothing) are kept.
     *
     * @param  Collection<int, PosSale>  $sales
     * @return array<string, list<array{qty: float, cost: float}>>
     */
    private function saleMovements(Collection $sales): array
    {
        $found = [];

        DB::table('inventory_ledgers')
            ->whereIn('vendor_id', $sales->pluck('vendor_id')->unique()->values())
            ->whereIn('reference', $sales->pluck('reference')->filter()->unique()->values())
            ->where('transaction_type', 'pos_sale')
            ->where('quantity_change', '<', 0)
            ->where('cost_total', '>', 0)
            ->orderBy('id')
            ->get(['reference', 'product_id', 'quantity_change', 'cost_total'])
            ->each(function ($row) use (&$found) {
                $found[$row->reference.'|'.$row->product_id][] = [
                    'qty'  => abs((float) $row->quantity_change),
                    'cost' => (float) $row->cost_total,
                ];
            });

        return $found;
    }

    /** @param  Collection<int, array{at: int, cost: float}>  $costs */
    private function latestBefore(Collection $costs, int $at): ?float
    {
        return $costs->filter(fn (array $c) => $c['at'] <= $at)->last()['cost'] ?? null;
    }

    /**
     * Per-base-unit cost of every received purchase of a product, oldest
     * first, dated when it was received (that is when its cost became the
     * product's cost).
     *
     * @return Collection<int, array{at: int, cost: float}>
     */
    private function purchaseCostsFor(int $productId): Collection
    {
        return $this->purchaseCosts[$productId] ??= DB::table('procurement_items')
            ->join('procurements', 'procurements.id', '=', 'procurement_items.procurement_id')
            ->where('procurement_items.product_id', $productId)
            ->where('procurements.status', Procurement::STATUS_APPROVED)
            ->whereNotNull('procurements.approved_at')
            ->orderBy('procurements.approved_at')
            ->orderBy('procurement_items.id')
            ->get([
                'procurements.approved_at',
                'procurement_items.unit_cost',
                // A delivery checked afterwards and found to cost something
                // else: the corrected figure is what the goods really cost.
                DB::raw('(SELECT c.verified_unit_cost FROM procurement_item_corrections c WHERE c.procurement_item_id = procurement_items.id ORDER BY c.id DESC LIMIT 1) as verified_unit_cost'),
            ])
            ->map(fn ($row) => [
                'at'   => CarbonImmutable::parse($row->approved_at, 'UTC')->getTimestamp(),
                'cost' => SaleLineCosting::knownCost($row->verified_unit_cost ?? $row->unit_cost),
            ])
            ->filter(fn (array $c) => $c['cost'] !== null)
            ->values();
    }

    /**
     * Cost batches on record for a product, oldest first — covers stock that
     * arrived without a purchase (an import, a count, a return).
     *
     * @return Collection<int, array{at: int, cost: float}>
     */
    private function layerCostsFor(int $productId): Collection
    {
        return $this->layerCosts[$productId] ??= StockCostLayer::query()
            ->where('product_id', $productId)
            ->where('unit_cost', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->get(['received_at', 'unit_cost'])
            ->map(fn (StockCostLayer $layer) => [
                'at'   => $layer->received_at->getTimestamp(),
                'cost' => (float) $layer->unit_cost,
            ])
            ->values();
    }

    private function currentCostFor(int $productId): ?float
    {
        if (! array_key_exists($productId, $this->currentCosts)) {
            $this->currentCosts[$productId] = SaleLineCosting::knownCost(Product::whereKey($productId)->value('cost_price'));
        }

        return $this->currentCosts[$productId];
    }

    /** @param  array<string, array{vendor_id: int, source: string, lines: int, sales: float, cost: float, profit: float}>  $totals */
    private function printSummary(array $totals, bool $dry): void
    {
        if ($totals === []) {
            $this->info('Nothing to fill.');

            return;
        }

        $names = Vendor::whereIn('id', collect($totals)->pluck('vendor_id')->unique())->pluck('name', 'id');

        $this->table(
            ['Shop', 'Cost from', 'Lines', 'Sales ₦', 'Cost ₦', 'Profit ₦'],
            collect($totals)
                ->sortBy(fn ($t) => [$names[$t['vendor_id']] ?? '', $t['source']])
                ->map(fn ($t) => [
                    $names[$t['vendor_id']] ?? "#{$t['vendor_id']}",
                    $t['source'],
                    number_format($t['lines']),
                    number_format($t['sales'], 2),
                    $t['source'] === 'no cost' ? '—' : number_format($t['cost'], 2),
                    $t['source'] === 'no cost' ? '—' : number_format($t['profit'], 2),
                ])
                ->values()
                ->all(),
        );

        $lines = collect($totals)->sum('lines');

        $this->info($dry
            ? 'Would fill '.number_format($lines).' line(s). Nothing was changed. Run again without --dry-run to save.'
            : 'Filled '.number_format($lines).' line(s).');
    }
}

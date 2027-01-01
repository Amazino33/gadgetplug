<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\InventoryLedger;
use App\Models\Product;
use App\Models\Store;
use App\Services\Products\PriceBelowCost;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds costs where a pack price was saved as the cost of one piece, and
 * works out what every figure built on them should have been.
 *
 * A ₦11,000 pack of 24 typed in as "₦11,000 a bottle" makes a delivery batch
 * at ₦11,000 a bottle. Each pack sold from it then books 24 × ₦11,000 =
 * ₦264,000 of cost, and the Sales & Profit report shows a loss that never
 * happened. The product forms and the Purchases terminal warn about this now,
 * but batches saved before those warnings are still on record.
 *
 * What is wrong, and what it becomes:
 *   - a batch (stock_cost_layers) whose cost per piece is at least
 *     $minRatio × the piece's selling price, divided by the pack it most
 *     likely belongs to (PriceBelowCost::packFor, the same guess the product
 *     form shows). A batch that is dear but not that dear, or that no pack
 *     brings under the selling price, is listed as "check by hand" and left.
 *   - the product's own cost price, by the same rule.
 *
 * What was built on a corrected batch, worked out again:
 *   - every stock movement out of that product and branch is replayed through
 *     the batches oldest first, exactly as StockCostLayers::consume drew them.
 *     The replay must first reproduce, with the old costs, every cost the
 *     movements recorded and every batch's quantity left. Only then are its
 *     figures used; otherwise that branch is marked "replay did not match".
 *   - the cost on each changed movement, and what copied it: the till sale
 *     line, the online order line, the picker's line and their settled sale.
 *   - sale lines costed some other way (unit_cost × qty, purchase history),
 *     or batch lines in a branch whose replay did not match, by the same
 *     pack rule on their own cost per piece, against what they sold for.
 *
 * plan() reads only. apply() takes the product lock the stock actions take,
 * plans again under it so no sale slips in between, and writes the plan.
 */
final class PackCostRepair
{
    /** Two pennies: each movement's cost is rounded once, as consume() does. */
    private const MONEY_EPSILON = 0.011;

    /**
     * @param  list<int>  $productIds  only these products; empty means all
     * @param  array<int, float>  $overrides  batch id => cost per piece to use instead of the guess
     * @param  list<int>  $skipLayers  batch ids to leave alone
     */
    public function __construct(
        private readonly int $vendorId,
        private readonly float $minRatio = 2.0,
        private readonly array $productIds = [],
        private readonly array $overrides = [],
        private readonly array $skipLayers = [],
        private readonly bool $useCostPrice = false,
    ) {}

    /**
     * Products that have anything this repair could touch.
     *
     * @return list<int>
     */
    public function candidates(): array
    {
        $only = fn ($q, string $column) => $q->when($this->productIds !== [], fn ($w) => $w->whereIn($column, $this->productIds));

        $fromLayers = $only(DB::table('stock_cost_layers as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('p.vendor_id', $this->vendorId)
            ->where('p.price', '>', 0)
            ->whereColumn('l.unit_cost', '>', 'p.price'), 'p.id')
            ->pluck('p.id');

        $fromLayers = $fromLayers->merge($this->overrides === [] ? [] : DB::table('stock_cost_layers as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('p.vendor_id', $this->vendorId)
            ->whereIn('l.id', array_keys($this->overrides))
            ->pluck('p.id'));

        $fromProducts = $only(DB::table('products as p')
            ->where('p.vendor_id', $this->vendorId)
            ->where('p.price', '>', 0)
            ->whereColumn('p.cost_price', '>', 'p.price'), 'p.id')
            ->pluck('p.id');

        // Lines costed some other way than their batches, dearer than they
        // sold for or than the product's piece price.
        $fromLines = $only(DB::table('pos_sale_items as i')
            ->join('pos_sales as s', 's.id', '=', 'i.pos_sale_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('s.vendor_id', $this->vendorId)
            ->whereNotNull('i.cost_source')
            ->where('i.cost_source', '!=', 'batch')
            ->where('i.line_cost', '>', 0)
            ->where('i.quantity', '>', 0)
            ->where(fn ($w) => $w->whereColumn('i.line_cost', '>', 'i.net_total')
                ->orWhereRaw('i.line_cost / i.quantity > p.price')), 'i.product_id')
            ->distinct()
            ->pluck('i.product_id');

        return $fromLayers->merge($fromProducts)->merge($fromLines)
            ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /** Everything this repair would change, for every candidate product. */
    public function plan(): array
    {
        return array_map(fn (int $id) => $this->planProduct(Product::findOrFail($id)), $this->candidates());
    }

    /**
     * Writes one product's plan, under the product lock, planning it again
     * there so the figures are the ones on record at the moment of writing.
     */
    public function applyProduct(int $productId): array
    {
        return DB::transaction(function () use ($productId) {
            $product = Product::whereKey($productId)->lockForUpdate()->firstOrFail();
            $plan = $this->planProduct($product);

            $this->write($product, $plan);

            return $plan;
        });
    }

    /**
     * What would change for one product.
     *
     * @return array{product_id: int, product: string, price: float,
     *   layers: list<array>, unsure: list<array>, product_cost: ?array,
     *   stores: list<array>, movements: list<array>, lines: list<array>,
     *   orders: list<array>, pickings: list<array>, notes: list<string>}
     */
    public function planProduct(Product $product): array
    {
        $price = (float) $product->price;

        // With --use-cost-price: the product's cost price today, when it is a
        // believable one (some cost, not above what one piece sells for).
        $fixedCost = $this->useCostPrice && $product->cost_price !== null
            && (float) $product->cost_price > 0 && (float) $product->cost_price <= $price
            ? round((float) $product->cost_price, 2)
            : null;
        $units = DB::table('product_units')
            ->where('product_id', $product->id)
            ->where('is_base', false)
            ->get(['name', 'price', 'conversion_factor'])
            ->map(fn ($u) => (array) $u)
            ->all();

        $plan = [
            'product_id' => $product->id, 'product' => $product->name, 'price' => $price,
            'layers' => [], 'unsure' => [], 'product_cost' => null, 'stores' => [],
            'movements' => [], 'lines' => [], 'orders' => [], 'pickings' => [], 'notes' => [],
        ];

        $storeNames = Store::query()->where('vendor_id', $product->vendor_id)->pluck('name', 'id');

        // ── 1. Batches ──────────────────────────────────────────────────
        $layers = DB::table('stock_cost_layers')->where('product_id', $product->id)->orderBy('id')->get();
        $newCost = [];

        // A cost per piece decided here, keyed by the old figure, so a sale
        // line or the cost price holding that same figure gets the same
        // answer: the batch's new cost, or left alone when the batch is
        // skipped or left for a person to check.
        $decided = [];
        $left = [];

        foreach ($layers as $layer) {
            if ($layer->unit_cost === null) {
                continue;
            }

            $old = (float) $layer->unit_cost;

            if (in_array((int) $layer->id, $this->skipLayers, true)) {
                $left[self::key($old)] = 'its batch was skipped';

                continue;
            }

            $row = [
                'layer_id' => (int) $layer->id,
                'store' => $storeNames[$layer->store_id] ?? "Branch #{$layer->store_id}",
                'received_at' => (string) $layer->received_at,
                'source' => $this->sourceLabel($layer),
                'received' => (float) $layer->quantity_received,
                'left' => (float) $layer->quantity_remaining,
                'old' => $old,
            ];

            if (array_key_exists((int) $layer->id, $this->overrides)) {
                $newCost[$layer->id] = round((float) $this->overrides[$layer->id], 2);
                $decided[self::key($old)] = ['cost' => $newCost[$layer->id], 'pack' => 'set by hand'];
                $plan['layers'][] = $row + ['new' => $newCost[$layer->id], 'pack' => 'set by hand'];

                continue;
            }

            // The owner has already put the right cost on the product: a
            // batch dearer than the piece sells for takes that cost.
            if ($fixedCost !== null && $old > $price && $old > $fixedCost) {
                $newCost[$layer->id] = $fixedCost;
                $decided[self::key($old)] = ['cost' => $fixedCost, 'pack' => 'cost price now'];
                $plan['layers'][] = $row + ['new' => $fixedCost, 'pack' => 'cost price now'];

                continue;
            }

            $guess = $this->guess($old, $price, $units);

            if ($guess === null) {
                continue;
            }

            if (isset($guess['unsure'])) {
                $left[self::key($old)] = 'its batch is left to check by hand';
                $plan['unsure'][] = $row + ['reason' => $guess['unsure']];

                continue;
            }

            $newCost[$layer->id] = $guess['cost'];
            $decided[self::key($old)] ??= ['cost' => $guess['cost'], 'pack' => $guess['pack']];
            $plan['layers'][] = $row + ['new' => $guess['cost'], 'pack' => $guess['pack']];
        }

        // A skipped or set batch wins over a guess for the same figure.
        foreach ($this->overrides as $id => $cost) {
            $layer = $layers->firstWhere('id', $id);
            if ($layer !== null && $layer->unit_cost !== null) {
                $decided[self::key((float) $layer->unit_cost)] = ['cost' => round((float) $cost, 2), 'pack' => 'set by hand'];
            }
        }
        $decided = array_diff_key($decided, $left);

        // ── 2. The product's own cost price ─────────────────────────────
        $costKey = $product->cost_price !== null ? self::key((float) $product->cost_price) : null;

        if ($costKey !== null && isset($decided[$costKey])) {
            $plan['product_cost'] = ['old' => (float) $product->cost_price, 'new' => $decided[$costKey]['cost'], 'pack' => $decided[$costKey]['pack']];
        } elseif ($costKey !== null && isset($left[$costKey])) {
            $plan['notes'][] = sprintf('Cost price ₦%s left as it is: %s.', number_format((float) $product->cost_price, 2), $left[$costKey]);
        } elseif ($product->cost_price !== null) {
            $guess = $this->guess((float) $product->cost_price, $price, $units);

            if ($guess !== null && ! isset($guess['unsure'])) {
                $plan['product_cost'] = ['old' => (float) $product->cost_price, 'new' => $guess['cost'], 'pack' => $guess['pack']];
            } elseif ($guess !== null) {
                $plan['notes'][] = sprintf('Cost price ₦%s left as it is: %s.', number_format((float) $product->cost_price, 2), $guess['unsure']);
            }
        }

        // ── 3. Replay each branch that has a corrected batch ────────────
        $changedLines = [];
        $unmatchedStores = [];

        foreach ($layers->whereIn('id', array_keys($newCost))->pluck('store_id')->unique() as $storeId) {
            $storeLayers = $layers->where('store_id', $storeId)->values();
            $moves = DB::table('inventory_ledgers')
                ->where('product_id', $product->id)
                ->where('store_id', $storeId)
                ->where('quantity_change', '<', 0)
                ->whereNotNull('cost_total')
                ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['id', 'transaction_type', 'reference', 'quantity_change', 'cost_total', 'created_at']);

            $result = $this->replay($storeLayers, $moves, $newCost, true)
                ?? $this->replay($storeLayers, $moves, $newCost, false);

            $plan['stores'][] = [
                'store' => $storeNames[$storeId] ?? "Branch #{$storeId}",
                'movements' => $moves->count(),
                'matched' => $result !== null,
            ];

            if ($result === null) {
                $unmatchedStores[] = (int) $storeId;
                $plan['notes'][] = sprintf(
                    '%s: the stock history did not replay to the costs on record, so its sales are corrected one line at a time by the pack rule instead.',
                    $storeNames[$storeId] ?? "Branch #{$storeId}",
                );

                continue;
            }

            foreach ($moves as $move) {
                $new = $result[$move->id];
                $old = round((float) $move->cost_total, 2);

                if (abs($new - $old) < 0.005) {
                    continue;
                }

                $plan['movements'][] = [
                    'ledger_id' => (int) $move->id, 'type' => $move->transaction_type,
                    'reference' => $move->reference, 'quantity' => abs((float) $move->quantity_change),
                    'old' => $old, 'new' => $new,
                ];

                $this->followMovement($plan, $product, $move, $old, $new, $changedLines);
            }
        }

        // ── 4. Lines not costed from a replayed batch ───────────────────
        DB::table('pos_sale_items as i')
            ->join('pos_sales as s', 's.id', '=', 'i.pos_sale_id')
            ->where('s.vendor_id', $this->vendorId)
            ->where('i.product_id', $product->id)
            ->where('i.line_cost', '>', 0)
            ->where('i.quantity', '>', 0)
            ->where(fn ($w) => $w
                ->where(fn ($x) => $x->whereNotNull('i.cost_source')->where('i.cost_source', '!=', 'batch'))
                ->orWhere(fn ($x) => $x->where('i.cost_source', 'batch')->whereIn('s.store_id', $unmatchedStores ?: [0])))
            ->orderBy('i.id')
            ->get(['i.id', 'i.quantity', 'i.net_total', 'i.line_cost', 'i.cost_source', 's.reference'])
            ->each(function ($line) use (&$plan, &$changedLines, $price, $units, $decided, $left, $fixedCost) {
                if (isset($changedLines[$line->id])) {
                    return;
                }

                $qty = (float) $line->quantity;
                $each = self::key((float) $line->line_cost / $qty);

                // The same figure as a batch: what was decided for the batch.
                if (isset($left[$each])) {
                    return;
                }

                $soldEach = (float) $line->net_total > 0 ? (float) $line->net_total / $qty : $price;
                $guess = $decided[$each] ?? $this->guess((float) $line->line_cost / $qty, $soldEach, $units);

                // Costed at more than it sold for, with a believable cost on
                // the product now: that cost, when asked to use it.
                if (($guess === null || isset($guess['unsure'])) && $fixedCost !== null
                    && (float) $line->line_cost / $qty > $soldEach && (float) $line->line_cost / $qty > $fixedCost) {
                    $guess = ['cost' => $fixedCost, 'pack' => 'cost price now'];
                }

                if ($guess === null || isset($guess['unsure'])) {
                    return;
                }

                $newCost = round($guess['cost'] * $qty, 2);
                $changedLines[$line->id] = true;
                $plan['lines'][] = [
                    'item_id' => (int) $line->id, 'reference' => $line->reference, 'quantity' => $qty,
                    'net_total' => (float) $line->net_total, 'old' => (float) $line->line_cost, 'new' => $newCost,
                    'how' => $line->cost_source === 'batch' ? 'pack rule (replay did not match)' : 'pack rule ('.$line->cost_source.')',
                    'cost_total' => null, 'unit_cost' => null,
                ];
            });

        return $plan;
    }

    /**
     * The cost per piece a pack price was mistaken for, or why it is left.
     *
     * @param  list<array>  $units
     * @return array{cost: float, pack: string}|array{unsure: string}|null null when the cost is not above the price
     */
    public function guess(float $cost, float $price, array $units): ?array
    {
        if ($cost <= 0 || $price <= 0 || $cost <= $price) {
            return null;
        }

        if ($cost < $this->minRatio * $price) {
            return ['unsure' => sprintf('%s× the selling price, too close to call', number_format($cost / $price, 1))];
        }

        $pack = PriceBelowCost::packFor($cost, $units);

        if ($pack === null) {
            return ['unsure' => 'the product has no pack to divide by'];
        }

        $each = round($cost / $pack['factor'], 2);

        if ($each > $price) {
            return ['unsure' => sprintf('÷ %d (%s) is ₦%s, still above the selling price', $pack['factor'], $pack['name'], number_format($each, 2))];
        }

        return ['cost' => $each, 'pack' => sprintf('%s of %d', $pack['name'], $pack['factor'])];
    }

    /**
     * Every movement's cost when its units are drawn oldest batch first, with
     * the new costs — or null when the same replay with the old costs does
     * not give back exactly what was recorded, which means the history holds
     * something this replay cannot see and its figures must not be used.
     *
     * $layersFirst decides a batch and a movement saved in the same second.
     *
     * @return array<int, float>|null ledger id => new cost
     */
    public function replay(Collection $layers, Collection $moves, array $newCost, bool $layersFirst): ?array
    {
        $at = fn ($value) => $value === null ? 0 : strtotime((string) $value);

        $events = [];
        foreach ($layers as $layer) {
            $events[] = [$at($layer->created_at ?? $layer->received_at), $layersFirst ? 0 : 1, (int) $layer->id, 'layer', $layer];
        }
        foreach ($moves as $move) {
            $events[] = [$at($move->created_at), $layersFirst ? 1 : 0, (int) $move->id, 'move', $move];
        }
        usort($events, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $pool = [];
        $result = [];

        foreach ($events as [, , $id, $kind, $row]) {
            if ($kind === 'layer') {
                $pool[$id] = [
                    'order' => [$at($row->received_at), $id],
                    'left' => (float) $row->quantity_received,
                    'old' => $row->unit_cost === null ? null : (float) $row->unit_cost,
                    'new' => array_key_exists($id, $newCost) ? $newCost[$id] : ($row->unit_cost === null ? null : (float) $row->unit_cost),
                ];
                uasort($pool, fn ($a, $b) => $a['order'] <=> $b['order']);

                continue;
            }

            $need = abs((float) $row->quantity_change);
            $old = 0.0;
            $new = 0.0;

            foreach ($pool as &$batch) {
                if ($need <= 0) {
                    break;
                }
                if ($batch['left'] <= 0) {
                    continue;
                }

                $take = min($need, $batch['left']);
                $old += $batch['old'] === null ? 0 : $take * $batch['old'];
                $new += $batch['new'] === null ? 0 : $take * $batch['new'];
                $batch['left'] = round($batch['left'] - $take, 3);
                $need = round($need - $take, 3);
            }
            unset($batch);

            if (abs(round($old, 2) - (float) $row->cost_total) > self::MONEY_EPSILON) {
                return null;
            }

            $result[$id] = round($new, 2);
        }

        foreach ($layers as $layer) {
            if (abs(($pool[(int) $layer->id]['left'] ?? 0) - (float) $layer->quantity_remaining) > 0.001) {
                return null;
            }
        }

        return $result;
    }

    /** What copied a movement's cost: the sale line, order line or picker line. */
    private function followMovement(array &$plan, Product $product, object $move, float $old, float $new, array &$changedLines): void
    {
        $ref = (string) $move->reference;

        if ($move->transaction_type === 'pos_sale') {
            $sale = DB::table('pos_sales')->where('vendor_id', $this->vendorId)->where('reference', $ref)->first(['id']);
            $items = $sale ? DB::table('pos_sale_items')->where('pos_sale_id', $sale->id)->where('product_id', $product->id)->orderBy('id')->get() : collect();
            $siblings = DB::table('inventory_ledgers')
                ->where('reference', $ref)->where('product_id', $product->id)
                ->where('transaction_type', 'pos_sale')->where('quantity_change', '<', 0)
                ->orderBy('id')->pluck('id')->values();

            // One stock movement per line, written in line order.
            $index = $siblings->search((int) $move->id);
            $item = $items->count() === $siblings->count() && $index !== false ? $items[$index] : null;

            if ($item === null) {
                $plan['notes'][] = "Sale {$ref}: could not tell which line the stock movement belongs to; its line was left.";

                return;
            }

            if ($item->cost_source !== 'batch') {
                return; // step 4 looks at it by the pack rule
            }

            if (abs((float) $item->line_cost - $old) > self::MONEY_EPSILON) {
                $plan['notes'][] = "Sale {$ref}: the line's cost ₦".number_format((float) $item->line_cost, 2).' is not its stock movement\'s ₦'.number_format($old, 2).'; left.';

                return;
            }

            $changedLines[$item->id] = true;
            $plan['lines'][] = [
                'item_id' => (int) $item->id, 'reference' => $ref, 'quantity' => (float) $item->quantity,
                'net_total' => (float) $item->net_total, 'old' => (float) $item->line_cost, 'new' => $new,
                'how' => 'batch replay',
                'cost_total' => $item->cost_total !== null && abs((float) $item->cost_total - $old) <= self::MONEY_EPSILON ? $new : null,
                'unit_cost' => null,
            ];

            return;
        }

        if ($move->transaction_type === 'dispatched') {
            $items = DB::table('order_items as oi')
                ->join('orders as o', 'o.id', '=', 'oi.order_id')
                ->where('o.reference', $ref)
                ->where('oi.vendor_id', $this->vendorId)
                ->where('oi.product_id', $product->id)
                ->get(['oi.id', 'oi.cost_total']);

            if ($items->count() !== 1 || $items[0]->cost_total === null) {
                $plan['notes'][] = "Order {$ref}: could not tell which order line the dispatch belongs to; left.";

                return;
            }

            // Several dispatches of one line add up on it, so move it by the difference.
            $plan['orders'][] = [
                'order_item_id' => (int) $items[0]->id, 'reference' => $ref,
                'old' => (float) $items[0]->cost_total, 'delta' => round($new - $old, 2),
            ];

            return;
        }

        if ($move->transaction_type === 'picking_out') {
            $qty = abs((float) $move->quantity_change);
            $taken = collect($plan['pickings'])->pluck('picking_item_id')->all();
            $item = DB::table('picking_items as pi')
                ->join('pickings as pk', 'pk.id', '=', 'pi.picking_id')
                ->where('pk.vendor_id', $this->vendorId)
                ->where('pk.reference', $ref)
                ->where('pi.product_id', $product->id)
                ->where('pi.quantity', $qty)
                ->whereNotIn('pi.id', $taken ?: [0])
                ->orderBy('pi.id')
                ->first(['pi.id', 'pi.unit_cost']);

            if ($item === null || $item->unit_cost === null) {
                $plan['notes'][] = "Picking {$ref}: could not find its line; left.";

                return;
            }

            $oldEach = (float) $item->unit_cost;
            $newEach = round($new / $qty, 2);
            $plan['pickings'][] = ['picking_item_id' => (int) $item->id, 'reference' => $ref, 'old' => $oldEach, 'new' => $newEach];

            // The picker's settled sales copy the picking line's cost per piece.
            DB::table('pos_sale_items as i')
                ->join('pos_sales as s', 's.id', '=', 'i.pos_sale_id')
                ->where('s.vendor_id', $this->vendorId)
                ->where('s.reference', 'like', 'PICK-%')
                ->where('i.product_id', $product->id)
                ->where('i.cost_source', 'batch')
                ->whereBetween('i.unit_cost', [$oldEach - 0.005, $oldEach + 0.005])
                ->orderBy('i.id')
                ->get(['i.id', 'i.quantity', 'i.net_total', 'i.line_cost', 's.reference'])
                ->each(function ($line) use (&$plan, &$changedLines, $newEach) {
                    if (isset($changedLines[$line->id])) {
                        return;
                    }

                    $cost = round($newEach * (float) $line->quantity, 2);
                    $changedLines[$line->id] = true;
                    $plan['lines'][] = [
                        'item_id' => (int) $line->id, 'reference' => $line->reference, 'quantity' => (float) $line->quantity,
                        'net_total' => (float) $line->net_total, 'old' => (float) $line->line_cost, 'new' => $cost,
                        'how' => 'picker settlement', 'cost_total' => $cost, 'unit_cost' => $newEach,
                    ];
                });
        }

        // Anything else (a count correction, a transfer out) keeps only the
        // movement's own corrected cost.
    }

    private function write(Product $product, array $plan): void
    {
        foreach ($plan['layers'] as $layer) {
            DB::table('stock_cost_layers')->where('id', $layer['layer_id'])->update(['unit_cost' => $layer['new'], 'updated_at' => now()]);
        }

        foreach ($plan['movements'] as $move) {
            DB::table('inventory_ledgers')->where('id', $move['ledger_id'])->update(['cost_total' => $move['new']]);
        }

        foreach ($plan['lines'] as $line) {
            $changes = [
                'line_cost' => $line['new'],
                'line_profit' => round($line['net_total'] - $line['new'], 2),
                'updated_at' => now(),
            ];

            if ($line['cost_total'] !== null) {
                $changes['cost_total'] = $line['cost_total'];
            }
            if ($line['unit_cost'] !== null) {
                $changes['unit_cost'] = $line['unit_cost'];
            }

            DB::table('pos_sale_items')->where('id', $line['item_id'])->update($changes);
        }

        foreach ($plan['orders'] as $order) {
            DB::table('order_items')->where('id', $order['order_item_id'])
                ->update(['cost_total' => DB::raw('cost_total + '.number_format($order['delta'], 2, '.', ''))]);
        }

        foreach ($plan['pickings'] as $picking) {
            DB::table('picking_items')->where('id', $picking['picking_item_id'])->update(['unit_cost' => $picking['new']]);
        }

        // Through the model, so the price history and activity log see it.
        if ($plan['product_cost'] !== null) {
            $product->update(['cost_price' => $plan['product_cost']['new']]);
        }

        if ($plan['layers'] !== [] || $plan['lines'] !== [] || $plan['product_cost'] !== null) {
            activity()
                ->performedOn($product)
                ->event('pack_cost_repair')
                ->withProperties([
                    'batches' => collect($plan['layers'])->map(fn ($l) => ['id' => $l['layer_id'], 'old' => $l['old'], 'new' => $l['new']])->all(),
                    'cost_price' => $plan['product_cost'],
                    'movements' => count($plan['movements']),
                    'sale_lines' => count($plan['lines']),
                    'cost_before' => round(collect($plan['lines'])->sum('old'), 2),
                    'cost_after' => round(collect($plan['lines'])->sum('new'), 2),
                ])
                ->log('Pack costs saved as a piece cost were corrected');
        }
    }

    /** A cost per piece as a key, to the penny. */
    private static function key(float $cost): string
    {
        return number_format($cost, 2, '.', '');
    }

    private function sourceLabel(object $layer): string
    {
        if ($layer->source_type === null) {
            return 'opening stock';
        }

        if (stripos((string) $layer->source_type, 'procurement') !== false) {
            $ref = DB::table('procurement_items as pi')
                ->join('procurements as p', 'p.id', '=', 'pi.procurement_id')
                ->where('pi.id', $layer->source_id)
                ->value('p.reference');

            return 'purchase '.($ref ?? "#{$layer->source_id}");
        }

        return class_basename((string) $layer->source_type).' #'.$layer->source_id;
    }
}

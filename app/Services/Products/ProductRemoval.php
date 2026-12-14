<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Actions\Inventory\AdjustStockAction;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\StockCostLayer;
use App\Support\Quantity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// What "Delete" does to a product: delete it, or archive it.
//
// A product that has been sold, bought, counted or moved is part of the shop's
// records. Its sale lines point at it (and the database refuses to let it go),
// its stock movements, cost batches and online order lines would be wiped with
// it, and an offline till that still has it could not sync a sale of it. So a
// product with any history is archived: hidden from the till, the shop and the
// reports, and back with one press of Restore. Only a product that has never
// been used is truly deleted.
//
// Every product delete in the vendor panel goes through here, so the rule is
// the same on the list, the pop-up and the full product page.
final class ProductRemoval
{
    public const DELETE = 'delete';

    public const ARCHIVE = 'archive';

    /** Already archived and kept for its history: nothing more to do. */
    public const KEEP = 'keep';

    /** Ledger reason for stock written off as its product is archived. */
    public const WRITE_OFF_REASON = 'archived_write_off';

    /**
     * Tables whose rows are the product's history, grouped as the owner is
     * told about them. Any row in any of these means archive, never delete.
     *
     * Everything else that points at a product is a part of it (photos,
     * units, barcodes, tags, search words, wishlists, aisle places, prices)
     * and goes with it. A table added later and missed here is still safe:
     * one with a plain foreign key makes the delete fail, and remove() then
     * archives instead.
     */
    private const HISTORY = [
        'sales'     => ['pos_sale_items'],
        'orders'    => ['order_items', 'shop_order_items'],
        'purchases' => ['procurement_items'],
        'movements' => ['inventory_ledgers', 'stock_cost_layers'],
        'counts'    => [
            'blind_count_entries', 'physical_stock_count_lines', 'stock_count_batch_items',
            'stock_take_entries', 'stock_take_results', 'stock_take_task_products',
            'audit_sessions', 'inventory_shortage_cases', 'stock_accountability_entries',
        ],
        'pickings'  => ['picking_items'],
    ];

    public function __construct(private readonly AdjustStockAction $adjust) {}

    /**
     * What Delete would do to each of these products, for the owner to see
     * before anything happens.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array{id: int, name: string, sku: ?string, status: string, action: string, history: array<string, int>, reasons: array<int, string>, stock: int|float, stock_value: float}>
     */
    public function plan(Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $ids = $products->pluck('id')->all();
        $history = $this->history($ids);
        $stock = $this->stockOnHand($ids);
        $values = $this->stockValues($products, $stock);

        return $products->map(function (Product $product) use ($history, $stock, $values) {
            $counts = $history[$product->id] ?? [];
            $onHand = $stock[$product->id] ?? 0;
            $used = $counts !== [] || $onHand != 0;

            return [
                'id'          => $product->id,
                'name'        => $product->name,
                'sku'         => $product->sku,
                'status'      => $product->status,
                'action'      => ! $used ? self::DELETE : ($product->status === 'archived' ? self::KEEP : self::ARCHIVE),
                'history'     => $counts,
                'reasons'     => $this->reasons($counts, $onHand),
                'stock'       => $onHand,
                'stock_value' => $values[$product->id] ?? 0.0,
            ];
        })->values()->all();
    }

    /**
     * Delete or archive each product, as plan() says, worked out again here
     * so a sale rung up since the owner looked is never lost.
     *
     * With $writeOffStock, stock still on hand in any branch is taken to zero
     * first, as a stock adjustment with its own reason, so the shelf value
     * leaves the books on the day the owner decided, not silently.
     *
     * @param  Collection<int, Product>  $products
     * @return array{deleted: int, archived: int, kept: int, written_off: int|float, deleted_names: array<int, string>, archived_names: array<int, string>, failed: array<int, string>}
     */
    public function remove(Collection $products, bool $writeOffStock = false, ?int $userId = null): array
    {
        $result = ['deleted' => 0, 'archived' => 0, 'kept' => 0, 'written_off' => 0, 'deleted_names' => [], 'archived_names' => [], 'failed' => []];
        $byId = $products->keyBy('id');

        foreach ($this->plan($products) as $line) {
            $product = $byId[$line['id']];

            try {
                if ($line['action'] === self::DELETE && $this->deleteIfUnused($product)) {
                    $result['deleted']++;
                    $result['deleted_names'][] = $product->name;

                    continue;
                }

                if ($writeOffStock && $line['stock'] > 0) {
                    $result['written_off'] = Quantity::add($result['written_off'], $this->writeOff($product, $userId));
                }

                if ($product->status === 'archived') {
                    $result['kept']++;

                    continue;
                }

                $product->update(['status' => 'archived']);
                $result['archived']++;
                $result['archived_names'][] = $product->name;
            } catch (\Throwable $e) {
                report($e);
                $result['failed'][] = $product->name;
            }
        }

        return $result;
    }

    /**
     * Bring archived products back. As a draft, as the full page's Restore
     * does: nothing goes live to customers until someone publishes it.
     *
     * @param  Collection<int, Product>  $products
     */
    public function restore(Collection $products): int
    {
        $restored = 0;

        foreach ($products as $product) {
            if ($product->status === 'archived') {
                $product->update(['status' => 'draft']);
                $restored++;
            }
        }

        return $restored;
    }

    /**
     * Delete the product if it is still unused. A foreign key the history
     * list does not know about refuses the delete; that is history too, so
     * the caller archives instead.
     */
    private function deleteIfUnused(Product $product): bool
    {
        try {
            return DB::transaction(function () use ($product) {
                // Locked and checked again inside the transaction: a sale that
                // lands between the plan and here must keep its product.
                Product::whereKey($product->id)->lockForUpdate()->first();

                if (($this->history([$product->id])[$product->id] ?? []) !== []
                    || ($this->stockOnHand([$product->id])[$product->id] ?? 0) != 0) {
                    return false;
                }

                $product->delete();

                return true;
            });
        } catch (QueryException $e) {
            // 23000: a row elsewhere still points at this product.
            if ((string) $e->getCode() === '23000') {
                return false;
            }

            throw $e;
        }
    }

    /** Take every branch's stock of this product to zero. Returns the units written off. */
    private function writeOff(Product $product, ?int $userId): int|float
    {
        $total = 0;

        $rows = ProductStoreStock::where('product_id', $product->id)->where('quantity', '>', 0)->get(['store_id', 'quantity']);

        foreach ($rows as $row) {
            $this->adjust->execute(
                productId:       $product->id,
                quantityChanged: -Quantity::of($row->quantity),
                transactionType: 'stock_adjustment',
                userId:          $userId,
                reference:       'Product archived',
                description:     'Written off when the product was archived',
                reasonCode:      self::WRITE_OFF_REASON,
                store:           (int) $row->store_id,
            );

            $total = Quantity::add($total, $row->quantity);
        }

        return $total;
    }

    /**
     * How many rows of each kind of history each product has.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array<string, int>>  product id => [group => count], groups with none left out
     */
    private function history(array $ids): array
    {
        $found = [];

        foreach (self::HISTORY as $group => $tables) {
            foreach ($tables as $table) {
                if (! $this->hasTable($table)) {
                    continue;
                }

                foreach (array_chunk($ids, 1000) as $chunk) {
                    $rows = DB::table($table)
                        ->whereIn('product_id', $chunk)
                        ->groupBy('product_id')
                        ->selectRaw('product_id, COUNT(*) as n')
                        ->pluck('n', 'product_id');

                    foreach ($rows as $productId => $n) {
                        $found[(int) $productId][$group] = ($found[(int) $productId][$group] ?? 0) + (int) $n;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Units on hand across every branch. Negative stock counts too: it is a
     * record of something sold that was never received.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int|float>
     */
    private function stockOnHand(array $ids): array
    {
        $stock = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = ProductStoreStock::whereIn('product_id', $chunk)
                ->groupBy('product_id')
                ->selectRaw('product_id, SUM(quantity) as qty')
                ->pluck('qty', 'product_id');

            foreach ($rows as $productId => $qty) {
                if ((float) $qty != 0) {
                    $stock[(int) $productId] = Quantity::of($qty);
                }
            }
        }

        return $stock;
    }

    /**
     * What the positive stock is worth at cost, the way StockValuation counts
     * it: each batch at its own cost, any units beyond the batches at the
     * product's cost price.
     *
     * @param  Collection<int, Product>  $products
     * @param  array<int, int|float>  $stock
     * @return array<int, float>
     */
    private function stockValues(Collection $products, array $stock): array
    {
        $ids = array_keys(array_filter($stock, fn ($q) => $q > 0));
        if ($ids === []) {
            return [];
        }

        $layers = StockCostLayer::whereIn('product_id', $ids)
            ->where('quantity_remaining', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_remaining) as qty, SUM(quantity_remaining * COALESCE(unit_cost, 0)) as value')
            ->get()
            ->keyBy('product_id');

        $values = [];
        foreach ($products->whereIn('id', $ids) as $product) {
            $layer = $layers[$product->id] ?? null;
            $beyond = max(0, $stock[$product->id] - (float) ($layer->qty ?? 0));

            $values[$product->id] = round((float) ($layer->value ?? 0) + $beyond * (float) ($product->cost_price ?? 0), 2);
        }

        return $values;
    }

    /**
     * The history in words, for the pop-up: "sold 340 times", "12 in stock".
     *
     * @param  array<string, int>  $counts
     * @return array<int, string>
     */
    private function reasons(array $counts, int|float $onHand): array
    {
        $plural = fn (int $n, string $one, string $many) => number_format($n) . ' ' . ($n === 1 ? $one : $many);

        $words = [];
        if ($n = $counts['sales'] ?? 0) {
            $words[] = 'sold ' . ($n === 1 ? 'once' : number_format($n) . ' times');
        }
        if ($n = $counts['orders'] ?? 0) {
            $words[] = 'in ' . $plural($n, 'online order', 'online orders');
        }
        if ($n = $counts['purchases'] ?? 0) {
            $words[] = 'on ' . $plural($n, 'purchase', 'purchases');
        }
        if ($n = $counts['counts'] ?? 0) {
            $words[] = 'counted ' . ($n === 1 ? 'once' : number_format($n) . ' times');
        }
        if ($n = $counts['pickings'] ?? 0) {
            $words[] = 'on ' . $plural($n, 'picking', 'pickings');
        }
        // Movements are listed only when nothing above explains them, e.g.
        // opening stock entered and never sold.
        if ($words === [] && ($n = $counts['movements'] ?? 0)) {
            $words[] = $plural($n, 'stock movement', 'stock movements');
        }
        if ($onHand > 0) {
            $words[] = Quantity::format($onHand, true) . ' in stock';
        } elseif ($onHand < 0) {
            $words[] = 'stock below zero (' . Quantity::format($onHand, true) . ')';
        }

        return $words;
    }

    private function hasTable(string $table): bool
    {
        static $known = [];

        return $known[$table] ??= Schema::hasTable($table);
    }
}

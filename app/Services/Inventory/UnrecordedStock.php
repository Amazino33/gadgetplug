<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\InventoryLedger;
use App\Models\StockTakeResult;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stock with no movement record behind it: what a branch holds of a product
 * minus every movement ever recorded there. Usually stock entered before
 * history was kept.
 *
 * A count cannot make that history up, and an approved count moves the shelf
 * and the records by the same amount, so the gap stays. What a count does is
 * confirm that the shelf really holds what the books say. Each approval keeps
 * the gap as it was then (stock_take_results.unexplained_qty); while it is
 * still the same, the product is "confirmed by a count", not a warning. If
 * the gap changes afterwards, something moved stock without a record again,
 * and it is a warning again.
 */
final class UnrecordedStock
{
    /** The gap for one product at one branch, now. */
    public static function for(int $productId, int $storeId): int|float
    {
        $held = DB::table('product_store_stock')
            ->where('product_id', $productId)
            ->where('store_id', $storeId)
            ->value('quantity') ?? 0;

        $recorded = InventoryLedger::query()
            ->where('product_id', $productId)
            ->where('store_id', $storeId)
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->sum('quantity_change');

        return Quantity::sub($held, (float) $recorded);
    }

    /**
     * The gap each product had when its latest approved count at this branch
     * confirmed the shelf (only approvals made since this was recorded).
     *
     * @return Collection<int, float> product id => gap then
     */
    public static function confirmed(int $storeId): Collection
    {
        $latest = StockTakeResult::query()
            ->where('store_id', $storeId)
            ->where('status', StockTakeResult::STATUS_APPROVED)
            ->whereNotNull('unexplained_qty')
            ->groupBy('product_id')
            ->selectRaw('MAX(id) as id');

        return DB::table('stock_take_results')
            ->whereIn('id', $latest)
            ->pluck('unexplained_qty', 'product_id')
            ->mapWithKeys(fn ($qty, $productId) => [(int) $productId => (float) $qty]);
    }
}

<?php

namespace App\Actions\Inventory;

use App\Exceptions\InsufficientStock;
use App\Models\InventoryLedger;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\Store;
use App\Services\Inventory\StockCostLayers;
use App\Services\Inventory\StoreStock;
use App\Support\Quantity;
use Carbon\CarbonInterface;
use Exception;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class AdjustStockAction
{
    /**
     * Units the last movement took beyond what the shelf held — non-zero only
     * when $allowNegative let a sale go below zero. Read straight after
     * execute(); the caller uses it to mark the sale's cost as estimated.
     */
    public int|float $lastShortfall = 0;

    /**
     * Units the last movement out took that no costed batch could account
     * for: drawn from a batch received without a cost, or beyond what the
     * batches on record held. Its ledger cost_total counts those units as
     * nothing, so a caller booking cost of goods sold must not trust it
     * alone when this is above zero.
     */
    public int|float $lastUncostedUnits = 0;

    /**
     * $unitCost: what units coming IN cost, when the caller knows (goods back
     * from a failed delivery re-enter at the cost they left with). Left null,
     * an inbound movement is costed at the product's current cost price, as
     * every caller before it has been.
     *
     * @param  bool  $allowNegative  Let this movement take stock below zero.
     *                               Off unless the caller has checked the
     *                               shop's and product's negative-stock rule.
     *
     * @throws Exception
     */
    public function execute(
        int $productId,
        int|float $quantityChanged,
        string $transactionType,
        ?int $userId = null,
        ?string $reference = null,
        ?string $description = null,
        ?int $auditSessionId = null,
        ?string $reasonCode = null,
        Store|int|null $store = null,
        ?float $unitCost = null,
        bool $allowNegative = false,
        ?CarbonInterface $occurredAt = null,
    ) {
        $this->lastShortfall = 0;
        $this->lastUncostedUnits = 0;
        $quantityChanged = Quantity::of($quantityChanged);

        return DB::transaction(function () use ($productId, $quantityChanged, $transactionType, $userId, $reference, $description, $auditSessionId, $reasonCode, $store, $unitCost, $allowNegative, $occurredAt) {
            // 1. PESSIMISTIC LOCK: Lock the product row until the transaction is done.
            // If POS tries to sell this at the exact same millisecond, it will be forced to wait.
            // Still the product row and not merely the store row: it is what
            // serialises every writer of this product across all its stores, so
            // the mirror recompute below cannot read a half-written total.
            $product = Product::where('id', $productId)->lockForUpdate()->firstOrFail();

            // 2. The row this movement actually lands on.
            $row = StoreStock::lockedRow($product, $store);

            // 3. Prevent negative stock on sales — now against what this store
            // holds, not the vendor-wide total. Selling from a store that has
            // none must fail even when another store is full.
            if ($quantityChanged < 0 && $row->quantity < abs($quantityChanged)) {
                if (! $allowNegative) {
                    throw new InsufficientStock('Insufficient stock for product: '.$product->name);
                }

                // Allowed below zero: the goods have left, so the row records
                // the debt and a later delivery or count settles it.
                $this->lastShortfall = Quantity::sub(abs($quantityChanged), max(0, $row->quantity));
            }

            // 4. Move the stock. products.stock_quantity is not touched here —
            // ProductStoreStockObserver derives it from this row.
            $row->quantity = Quantity::add($row->quantity, $quantityChanged);
            $row->save();

            // 4b. Keep the cost batches in step with the units. Inside this
            // same transaction and under the same product lock taken above, so
            // the layers can never disagree with the row they describe.
            $movement = StockCostLayers::applyMovement($product, $row->store_id, $quantityChanged, $unitCost);

            if ($movement !== null) {
                $this->lastUncostedUnits = Quantity::add($movement['uncosted_units'], $movement['shortfall']);
            }

            // 5. Record the immutable movement in the ledger, carrying what the
            // units actually cost when they left. That figure is what the caller
            // books as cost of goods sold — it is returned on the ledger rather
            // than through a changed return type so every existing caller of
            // this action keeps working untouched.
            $ledger = InventoryLedger::create([
                'vendor_id' => $product->vendor_id,
                'store_id' => $row->store_id,
                'product_id' => $product->id,
                'user_id' => $userId,
                'transaction_type' => $transactionType,
                'quantity_change' => $quantityChanged,
                'cost_total' => $movement['cost'] ?? null,
                'reference' => $reference,
                'description' => $description,
                'audit_session_id' => $auditSessionId,
                'reason_code' => $reasonCode,
                // When the goods actually moved. Null means now; only a till
                // sale, which may sync long after it was rung, knows earlier.
                'occurred_at' => $occurredAt,
            ]);

            // A cashier is deliberately allowed to sell into stock an online
            // order has reserved — the goods are physically there, and a rider
            // who never shows up shouldn't leave them dead on the shelf. But
            // that's a decision only the storekeeper can see is happening if
            // told, so a sale that pushes this store's row into deficit
            // (reserved now exceeds what's physically left) flags whichever
            // online order(s) were counting on it. Scoped to 'pos_sale' only —
            // every other transaction type (restock, audit_correction, refund)
            // moves stock for reasons that have nothing to do with this.
            if ($transactionType === 'pos_sale' && $row->reserved > $row->quantity) {
                $this->notifyOfOversoldReservation($product, $row);
            }

            return $ledger;
        });
    }

    private function notifyOfOversoldReservation(Product $product, ProductStoreStock $row): void
    {
        $atRiskOrders = Order::whereIn('status', ['pending', 'confirmed', 'paid', 'packed'])
            ->whereHas('items', fn ($q) => $q
                ->where('product_id', $product->id)
                ->whereHas('storeAllocations', fn ($sa) => $sa->where('store_id', $row->store_id)))
            ->with('items.vendor.users', 'items.vendor.user')
            ->get();

        if ($atRiskOrders->isEmpty()) {
            return;
        }

        $shortBy = $row->reserved - $row->quantity;

        foreach ($atRiskOrders as $order) {
            $vendor = $order->items->first(fn ($item) => $item->product_id === $product->id)?->vendor;

            if (! $vendor) {
                continue;
            }

            $recipients = $vendor->users()->get()
                ->push($vendor->user)
                ->filter()
                ->unique('id');

            foreach ($recipients as $user) {
                Notification::make()
                    ->title('POS sale oversold a reservation')
                    ->body("{$product->name} was sold at the till, but order #{$order->reference} was counting on {$shortBy} of that same stock. Check whether that order can still be fulfilled.")
                    ->icon('heroicon-o-exclamation-triangle')
                    ->danger()
                    ->sendToDatabase($user);
            }
        }
    }
}

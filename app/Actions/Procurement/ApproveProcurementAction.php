<?php

namespace App\Actions\Procurement;

use App\Models\InventoryLedger;
use App\Models\Procurement;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\Store;
use App\Services\Inventory\StockCostLayers;
use App\Services\Inventory\StoreStock;
use App\Services\Products\PriceBelowCost;
use App\Services\Products\PriceHistoryRecorder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ApproveProcurementAction
{
    /**
     * $store is a fallback only, for orders raised before a procurement
     * carried its own destination. The order's own store_id wins whenever it
     * has one — the branch is a decision made when the order is raised, not a
     * side effect of which store the approver happens to be working in.
     */
    public function execute(Procurement $procurement, Store|int|null $store = null): void
    {
        // Open covers a batch nobody has questioned and one that has been
        // argued back and forth — both are deliveries still waiting to be
        // received. Only 'approved' and 'voided' are closed.
        if (! $procurement->isOpen()) {
            throw new RuntimeException('Only pending procurements can be approved.');
        }

        // Every cost and price this changes is recorded as this purchase's.
        PriceHistoryRecorder::during('purchase', $procurement->reference, fn () => DB::transaction(function () use ($procurement, $store) {
            $approverId  = auth()->id();
            $destination = $procurement->store_id ?? $store;

            // Items that cannot be received here, collected rather than thrown
            // on sight: approving is a single decision, so the approver should
            // see everything wrong with the order at once instead of fixing it
            // one item per attempt.
            $blocked = [];
            $destinationId = null;

            foreach ($procurement->items()->with(['product', 'corrections'])->get() as $item) {
                // What the two sides settled on, which is what the storekeeper
                // wrote down whenever nobody disagreed with it. Receiving the
                // verified figure is the whole reason the argument happens
                // before this point rather than after: the shelf, the cost
                // layer and the ledger are all written once, correctly, and
                // never need an adjusting entry to walk back a wrong receipt.
                $quantity = $item->verifiedQuantity();
                $unitCost = $item->verifiedUnitCost();
                // Locked for the same reason the inventory actions lock it: it
                // serialises every writer of this product, which is what lets
                // the stock mirror be recomputed without racing.
                $product = Product::where('id', $item->product_id)->lockForUpdate()->firstOrFail();

                $row = StoreStock::lockedRow($product, $destination);
                $rehomedTo = null;

                // Every item resolves to the same branch, so the first one
                // settles where this order is landing — including when the
                // order predates the column and StoreStock fell back to the
                // vendor's default store.
                $destinationId ??= $row->store_id;

                // A product lives in exactly one branch — the till and the
                // inventory screens both read it that way. So receiving into a
                // branch that is not the product's home would put stock where
                // neither branch can see it: absent from this one because the
                // product is not homed here, and absent from its home branch
                // because the units are not in that row.
                if ((int) $product->store_id !== (int) $row->store_id) {
                    $heldElsewhere = ProductStoreStock::where('product_id', $product->id)
                        ->where('store_id', '!=', $row->store_id)
                        ->where(fn ($q) => $q->where('quantity', '>', 0)->orWhere('reserved', '>', 0))
                        ->exists();

                    // Holding nothing anywhere else, the product has no branch
                    // it is meaningfully tied to, so the order's destination
                    // becomes its home. This is what lets a newly opened
                    // branch be stocked by procurement at all.
                    if ($heldElsewhere) {
                        $blocked[] = $product->name;

                        continue;
                    }

                    $rehomedTo = $row->store_id;
                }

                $row->quantity += $quantity;
                $row->save();

                // The batch, at what this order actually paid for it — not at
                // the product's cost_price, which the update below is about to
                // overwrite with this same figure anyway. Recording the layer
                // here is what stops the next, dearer delivery revaluing these
                // units along with its own.
                StockCostLayers::receive(
                    productId: $product->id,
                    storeId: $row->store_id,
                    quantity: $quantity,
                    unitCost: $unitCost,
                    source: $item,
                );

                $changes = [
                    'cost_price' => $unitCost,
                    'price' => $item->selling_price,
                ];

                if ($rehomedTo !== null) {
                    $changes['store_id'] = $rehomedTo;
                }

                $product->update($changes);

                InventoryLedger::create([
                    'vendor_id' => $procurement->vendor_id,
                    'store_id' => $row->store_id,
                    'product_id' => $item->product_id,
                    'user_id' => $approverId,
                    'transaction_type' => 'restock',
                    'quantity_change' => $quantity,
                    'reference' => $procurement->reference,
                    'description' => "Procurement approved: {$procurement->reference}",
                ]);
            }

            if ($blocked !== []) {
                // Thrown inside the transaction, so nothing above it lands:
                // an order is received whole or not at all.
                $branch = Store::find($destinationId)?->name ?? 'this branch';

                throw new RuntimeException(sprintf(
                    '%s cannot be received into %s: %s already stocked at another branch. Create a separate product for this branch, or move that stock first.',
                    $procurement->reference,
                    $branch,
                    implode(', ', $blocked),
                ));
            }

            $procurement->update([
                'status' => Procurement::STATUS_APPROVED,
                'approved_by' => $approverId,
                'approved_at' => now(),
            ]);

            // What the delivery actually cost, once both sides agreed on it.
            // Skipped when nothing was corrected so an untouched batch keeps
            // the total it was recorded with, rather than having it silently
            // restated by a recalculation it never asked for.
            if ($procurement->hasCorrections()) {
                $procurement->recalculateFromVerified();
            }

            // A new cost can leave a crate, half crate or wholesale price that
            // nobody updated selling at a loss. Checked once everything —
            // including unit prices set in the same purchase — is committed,
            // and never allowed to undo a delivery that went through.
            DB::afterCommit(function () use ($procurement) {
                try {
                    PriceBelowCost::notifyForPurchase($procurement);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }));
    }
}

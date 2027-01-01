<?php

namespace App\Http\Controllers\Pos;

use App\Actions\Finance\RecognizePosSaleRevenueAction;
use App\Actions\Inventory\AdjustStockAction;
use App\Actions\Pos\ChargeCustomerDebtAction;
use App\Actions\Pos\RecordSaleReversalAction;
use App\Actions\Pos\ReverseCustomerDebtAction;
use App\Http\Controllers\Controller;
use App\Models\PosCustomer;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Rules\QuantityStep;
use App\Services\Inventory\NegativeStock;
use App\Services\Inventory\TillStore;
use App\Services\Pos\DiscountApproval;
use App\Services\Pos\HalfPricing;
use App\Services\Pos\PosPriceFloor;
use App\Services\Pos\SaleLineCosting;
use App\Services\Pos\SaleLineResolver;
use App\Support\Pos\SaleTenders;
use App\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosSaleController extends Controller
{
    /**
     * The ledger line for a sale. Unchanged for a line sold in its base unit;
     * a crate reads "x1 Crate (24)" so the movement explains itself.
     */
    /**
     * What returning $quantity base units of a line refunds, for a shop that
     * sells halves.
     *
     * The line's money as a function of how much of it there is — whole units
     * at the sold unit price, a half at the half price — evaluated before and
     * after this return. Returning ½ of "1½ Crates for ₦15,300" refunds the
     * ₦5,200 the half cost; a second ½ refunds ₦4,900; every return together
     * comes to exactly what the line cost, less its discount.
     */
    public static function exactRefund(PosSaleItem $line, int|float $alreadyReturned, int|float $quantity): float
    {
        $sold = Quantity::of($line->unit_qty ?? $line->quantity);
        $factor = $line->unit_qty ? (float) $line->quantity / (float) $line->unit_qty : 1.0;
        $price = (float) ($line->sold_unit_price ?? $line->unit_price);
        $half = $line->half_unit_price !== null ? (float) $line->half_unit_price : null;

        $before = Quantity::of((float) $alreadyReturned / $factor);
        $after = Quantity::of(((float) $alreadyReturned + (float) $quantity) / $factor);

        $gross = HalfPricing::lineTotal($price, $half, $after) - HalfPricing::lineTotal($price, $half, $before);
        $discount = (float) $line->discount_amount * (($after - $before) / max($sold, 0.001));

        return round($gross - $discount, 2);
    }

    public static function stockDescription(string $prefix, array $item): string
    {
        if (! empty($item['unit_qty']) && Quantity::of($item['unit_qty']) !== Quantity::of($item['quantity'])) {
            return "{$prefix} — {$item['product_name']} x{$item['unit_qty']} {$item['unit_name']} ({$item['quantity']})";
        }

        return "{$prefix} — {$item['product_name']} x{$item['quantity']}";
    }

    /**
     * Cost for a line that sold below zero stock. There were no purchase
     * batches for the missing units, so the product's current cost price
     * stands in for all of them and the line says so.
     */
    public static function estimatedCost(array $item, $costPrice, $batchCost): array
    {
        return [
            'cost_estimated' => true,
            'unit_cost' => $costPrice,
            'cost_total' => $costPrice !== null
                ? round((float) $costPrice * Quantity::of($item['quantity']), 2)
                : $batchCost,
        ];
    }

    /** Whether this payload puts any part of the sale on credit. */
    private function salePayloadHasDebt(Request $request): bool
    {
        return SaleTenders::hasDebt($request->payment_method, $request->payments);
    }

    public function store(Request $request, AdjustStockAction $adjustStock, PosPriceFloor $priceFloor, RecognizePosSaleRevenueAction $revenue): JsonResponse
    {
        // Read before validating: whether a line may hold a half is the shop's.
        $halvesVendor = Vendor::find($request->input('vendor_id'));

        $request->validate([
            'vendor_id' => 'required|integer',
            // The till's own id for this checkout. Not required — an older
            // client may not send one — but when present it makes this endpoint
            // idempotent, which is what stops a lost response becoming a second
            // sale of the same goods.
            'offline_id' => 'nullable|string|max:64',
            // Minted by the till so the QR on the paper can be printed before
            // the server has seen the sale. Uniqueness is checked below the
            // replay branch, not here: a replay carries its own token.
            'public_token' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9]{16}\z/'],
            // Where and by whom the till says this sale was rung — the same
            // two fields the sync path honours.
            'store_id' => 'nullable|integer',
            'cashier_id' => 'nullable|integer',
            'pos_session_id' => 'nullable|integer',
            'customer_id' => 'nullable|integer',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.product_name' => 'required|string',
            'items.*.product_sku' => 'nullable|string',
            'items.*.unit_price' => 'required|numeric|min:0',
            // Whole, or a half-step for a shop that sells halves — by the
            // switch as it is right now. (Offline sync is kinder; see there.)
            'items.*.quantity' => ['required', 'numeric', new QuantityStep($halvesVendor)],
            'items.*.discount_amount' => 'nullable|numeric|min:0',
            // Selling units. All optional: a till without them sends the
            // lines it always did and they are read exactly as before.
            'items.*.product_unit_id' => 'nullable|integer',
            'items.*.unit_qty' => ['nullable', 'numeric', new QuantityStep($halvesVendor)],
            'items.*.half_unit_price' => 'nullable|numeric|min:0',
            'items.*.price_type' => 'nullable|in:retail,wholesale',
            'discount_amount' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|in:percentage,fixed',
            'discount_scope' => 'nullable|in:item,cart',
            // Accepted for older tills but never stored: who approved a
            // discount is read off the signed approval below, not taken from
            // the till.
            'discount_approved_by' => 'nullable|integer',
            'discount_approval' => 'nullable|string|max:1024',
            'vat_rate' => 'nullable|numeric|min:0|max:100',
            'payment_method' => 'required|in:cash,card,bank_transfer,split,debt',
            'amount_tendered' => 'nullable|numeric|min:0',
            'bank_transfer_reference' => 'nullable|string|max:50',
            // 'nullable' is required here even though 'required_if' is present:
            // every non-split sale sends `payments: null` explicitly (not
            // omitted), and without 'nullable' Laravel still runs 'array'/'min'
            // against that null value — rejecting EVERY plain cash/card/bank
            // transfer sale with "the payments field must be an array."
            'payments' => 'nullable|required_if:payment_method,split|array|min:2',
            'payments.*.method' => 'required_if:payment_method,split|in:cash,card,bank_transfer,debt',
            'payments.*.amount' => 'required_if:payment_method,split|numeric|min:0.01',
            'payments.*.reference' => 'nullable|string|max:50',
        ]);

        // Debt has to be owed by somebody. The till blocks this at the payment
        // screen, so reaching here without a customer means the payload was
        // hand-built — and an anonymous debt is worse than a refused sale,
        // because nobody can ever be asked to pay it.
        if ($this->salePayloadHasDebt($request) && ! $request->customer_id) {
            throw ValidationException::withMessages([
                'customer_id' => 'A credit sale must be attached to a customer.',
            ]);
        }

        $vendor = Vendor::findOrFail($request->vendor_id);

        if (! ($vendor->pos_debt_enabled ?? true) && $this->salePayloadHasDebt($request)) {
            throw ValidationException::withMessages([
                'payment_method' => 'This shop does not sell on credit.',
            ]);
        }

        // The till sends an id, and an id alone says nothing about whose
        // customer it is. Attached unchecked, a sale (and a credit sale's debt)
        // could land on another shop's customer.
        if ($request->filled('customer_id') && ! PosCustomer::withTrashed()->where('vendor_id', $vendor->id)->whereKey($request->customer_id)->exists()) {
            throw ValidationException::withMessages([
                'customer_id' => 'That customer is not one of this shop\'s customers.',
            ]);
        }

        // And by somebody who can be asked for it.
        if ($this->salePayloadHasDebt($request) && ! PosCustomer::withTrashed()->find($request->customer_id)?->canOwe()) {
            throw ValidationException::withMessages([
                'customer_id' => 'Add the customer\'s name and phone to record a debt.',
            ]);
        }

        if ($request->filled('cashier_id') && (int) $request->cashier_id !== $request->user()->id) {
            throw ValidationException::withMessages([
                'cashier_id' => 'This sale was rung by another cashier.',
            ]);
        }

        // Settled before the transaction so an unclear branch is answered as
        // exactly that (TillBranchUnclear renders its own 422), not folded into
        // the generic "sale rejected" below.
        $storeId = TillStore::forSale(
            $request->user(),
            (int) $request->vendor_id,
            $request->filled('store_id') ? (int) $request->store_id : null,
        );

        // Its own "sell below zero" setting, when it has one.
        $branch = Store::find($storeId);

        // A replay of a checkout that already landed returns the original sale
        // rather than ringing it up again. Matched on this vendor's full
        // checkout id, the same as PosSyncController, so a sale that committed
        // here but whose response never reached the till is recognised when
        // the queue re-sends it. Never on the reference alone: that is only 8
        // characters shared by every vendor, and matching on it once handed a
        // till another shop's sale.
        $offlineId = $request->input('offline_id');

        if ($offlineId && ($existing = PosSale::findReplay((int) $request->vendor_id, $offlineId))) {
            return response()->json($existing->load(['items', 'payments']), 200);
        }

        $reference = PosSale::referenceFor($offlineId);

        // A token that already opens a different sale is refused: the printed
        // QR would show someone else's receipt.
        if ($request->filled('public_token') && PosSale::where('public_token', $request->public_token)->exists()) {
            throw ValidationException::withMessages([
                'public_token' => 'The receipt token on this sale already belongs to a different sale.',
            ]);
        }

        // Lines sold in a unit become base quantities here, from the server's
        // own unit records. Lines without a unit come back untouched.
        $resolver = app(SaleLineResolver::class);
        $lines = $resolver->resolve($vendor, $request->items);
        $products = $resolver->products();

        try {
            // Five attempts, not one. A deadlock is transient by definition:
            // MySQL kills one of the two transactions precisely so the other can
            // finish, and the killed one succeeds on a retry. Laravel re-runs
            // the closure for exactly this class of error.
            $sale = DB::transaction(function () use ($request, $adjustStock, $priceFloor, $vendor, $revenue, $reference, $offlineId, $storeId, $branch, $lines, $products) {
                $subtotal = collect($lines)->sum(function ($item) {
                    return $item['line_gross'] - ($item['discount_amount'] ?? 0);
                });

                $cartDiscount = (float) ($request->discount_amount ?? 0);

                // Prices arrive from the till, so they're a claim rather than a
                // fact — nothing above this point stops a client posting any price
                // it likes. Checked on the pre-VAT goods value: VAT is collected on
                // the customer's behalf, not margin the store gets to give away.
                $priceFloor->guard($vendor, $lines, $subtotal - $cartDiscount);

                // Who allowed the discount, from the signed approval — never from
                // the till. Checked after the floor, as the sync path does, so a
                // discount that is too deep is told so rather than "unapproved".
                $discountApprovedBy = app(DiscountApproval::class)->approverFor(
                    vendorId: (int) $request->vendor_id,
                    checkoutId: $offlineId,
                    tokenSent: $request->exists('discount_approval'),
                    token: $request->input('discount_approval'),
                    discount: $cartDiscount,
                    subtotal: $subtotal,
                    soldAt: now(),
                );

                $vatRate = (float) ($request->vat_rate ?? 7.5);
                $vatAmount = round(($subtotal - $cartDiscount) * ($vatRate / 100), 2);
                $total = $subtotal - $cartDiscount + $vatAmount;
                $isSplit = $request->payment_method === 'split';

                if ($isSplit) {
                    SaleTenders::check($request->payments, $total);
                }

                // For split: cash tendered = sum of cash portions; change = cash tendered - cash owed
                $cashTendered = $isSplit
                    ? collect($request->payments)->where('method', 'cash')->sum('amount')
                    : (float) ($request->amount_tendered ?? $total);
                $change = max(0, $cashTendered - ($isSplit
                    ? collect($request->payments)->where('method', 'cash')->sum('amount') - max(0, collect($request->payments)->sum('amount') - $total)
                    : $total));

                // Simpler change calculation: total tendered minus total due
                $totalTendered = $isSplit
                    ? collect($request->payments)->sum('amount')
                    : $cashTendered;
                $change = max(0, $totalTendered - $total);

                $sale = PosSale::create([
                    'reference' => $reference,
                    'offline_id' => $offlineId,
                    'public_token' => $request->public_token,
                    'vendor_id' => $request->vendor_id,
                    // The branch the till was rung in — see TillStore::forSale().
                    'store_id' => $storeId,
                    'pos_session_id' => $request->pos_session_id,
                    'cashier_id' => $request->user()->id,
                    'customer_id' => $request->customer_id,
                    'subtotal' => $subtotal,
                    'discount_amount' => $cartDiscount,
                    'discount_type' => $request->discount_type,
                    'discount_scope' => $request->discount_scope,
                    'discount_approved_by' => $discountApprovedBy,
                    'vat_amount' => $vatAmount,
                    'total' => $total,
                    'payment_method' => $request->payment_method,
                    'amount_tendered' => $isSplit ? $totalTendered : $cashTendered,
                    'change_given' => $change,
                    'bank_transfer_reference' => $isSplit ? null : $request->bank_transfer_reference,
                    'status' => 'completed',
                    'synced' => true,
                    'synced_at' => now(),
                    'completed_at' => now(),
                ]);

                // Write split payment rows
                if ($isSplit) {
                    foreach ($request->payments as $p) {
                        PosSalePayment::create([
                            'pos_sale_id' => $sale->id,
                            'method' => $p['method'],
                            'amount' => $p['amount'],
                            'reference' => $p['reference'] ?? null,
                        ]);
                    }
                }

                // A sale paid entirely on credit is not a split, but it still gets a
                // tender row. Every downstream reader then answers "how much of this
                // walked out unpaid?" the same way — by summing debt tenders —
                // instead of special-casing the sale-level columns.
                if ($request->payment_method === 'debt') {
                    PosSalePayment::create([
                        'pos_sale_id' => $sale->id,
                        'method' => 'debt',
                        'amount' => $total,
                        'reference' => null,
                    ]);
                }

                // Cost is read once up front rather than per line: profit reporting
                // needs what each item cost AT THIS MOMENT, and a later restock must
                // not retroactively change what this sale earned.
                $costPrices = Product::whereIn('id', collect($lines)->pluck('product_id'))
                    ->pluck('cost_price', 'id');

                // Kept against the payload's own line numbers, so the batch cost
                // worked out during the stock pass below lands back on the right
                // line even when the same product appears on the cart twice.
                $saleItems = [];

                foreach ($lines as $line => $item) {
                    $lineDiscount = (float) ($item['discount_amount'] ?? 0);
                    $lineTotal = $item['line_gross'] - $lineDiscount;

                    $saleItems[$line] = PosSaleItem::create([
                        'pos_sale_id' => $sale->id,
                        'product_id' => $item['product_id'],
                        'product_name' => $item['product_name'],
                        'product_sku' => $item['product_sku'] ?? null,
                        'product_unit_id' => $item['product_unit_id'],
                        'unit_name' => $item['unit_name'],
                        'unit_qty' => $item['unit_qty'],
                        'sold_unit_price' => $item['sold_unit_price'],
                        'half_unit_price' => $item['half_unit_price'] ?? null,
                        'price_type' => $item['price_type'],
                        'unit_price' => $item['unit_price'],
                        'unit_cost' => $costPrices[$item['product_id']] ?? null,
                        'quantity' => $item['quantity'],
                        'discount_amount' => $lineDiscount,
                        'total' => $lineTotal,
                    ]);
                }

                // Stock is deducted in a second pass, ordered by product id.
                //
                // AdjustStockAction takes a row lock on each product. Walking the
                // cart in its own order means two tills selling the same two
                // products in opposite orders each hold what the other needs — a
                // deadlock, which MySQL resolves by killing one sale outright. That
                // is the "Serialization failure: 1213" the cashiers were seeing.
                // A single agreed order makes the cycle impossible to form.
                // keys() rather than values(): the line numbers are what tie each
                // movement back to the sale line it belongs to, and the sort still
                // gives the single agreed product order the deadlock fix needs.
                $stockOrder = collect($lines)->sortBy('product_id')->keys();

                foreach ($stockOrder as $line) {
                    $item = $lines[$line];
                    $product = $products->get((int) $item['product_id']);

                    // Deduct physical stock immediately (POS = item leaves the shelf now)
                    $ledger = $adjustStock->execute(
                        productId: $item['product_id'],
                        quantityChanged: -$item['quantity'],
                        transactionType: 'pos_sale',
                        userId: $request->user()->id,
                        reference: $sale->reference,
                        description: self::stockDescription('Shop sale', $item),
                        // Off the shelf the customer is standing at, not the
                        // vendor's default branch.
                        store: $sale->store_id,
                        // Refused below zero unless this product, this branch or
                        // the shop has chosen to allow it — in which case the sale
                        // goes through and the shortfall shows on the Negative
                        // Stock report.
                        allowNegative: $product ? NegativeStock::allowed($product, $vendor, $branch) : false,
                    );

                    // What these units genuinely cost, from the batches they came
                    // out of, rather than the product's current cost_price the line
                    // was provisionally stamped with above. Left alone when the
                    // batches could not say — the unit_cost snapshot still stands
                    // as the fallback, exactly as before.
                    if ($adjustStock->lastShortfall > 0) {
                        $saleItems[$line]->update(self::estimatedCost($item, $costPrices[$item['product_id']] ?? null, $ledger?->cost_total));
                    } elseif ($ledger?->cost_total !== null) {
                        $saleItems[$line]->update([
                            'cost_total' => $ledger->cost_total,
                            // Some units came from batches with no cost: the
                            // batch figure is short, so profit falls back to
                            // unit_cost (SaleLineCosting).
                            'cost_estimated' => $adjustStock->lastUncostedUnits > 0,
                        ]);
                    }
                }

                // What each line earned: its share of a cart discount, its cost
                // and its profit, saved once so every report reads the same.
                SaleLineCosting::stamp($sale);

                // Inside the sale's transaction: goods leaving on credit and the
                // debt that records it must land together or not at all.
                app(ChargeCustomerDebtAction::class)->execute($sale);

                $revenue->execute($sale);

                return $sale;
            }, 5);
        } catch (ValidationException $e) {
            throw $e;
        } catch (UniqueConstraintViolationException $e) {
            // Two attempts at the same checkout arrived together and the other
            // one saved first. Answered as the replay it is.
            if ($offlineId && ($existing = PosSale::findReplay((int) $request->vendor_id, $offlineId))) {
                return response()->json($existing->load(['items', 'payments']), 200);
            }

            return response()->json(['message' => $e->getMessage(), 'code' => 'sale_rejected'], 422);
        } catch (\Throwable $e) {
            // A business-rule failure (e.g. insufficient stock) inside the
            // transaction previously surfaced as an opaque 500 with no message
            // in production — the till's frontend then silently treated that
            // identically to a network drop and queued the sale offline forever,
            // never telling the cashier the goods were never actually deducted
            // or recorded. Report it plainly instead so the till can react to it now.
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'sale_rejected',
            ], 422);
        }

        if ($sale->discount_approved_by === null && (float) $sale->discount_amount > 0) {
            self::logUnverifiedDiscount($request->user(), $sale, $request->input('discount_approved_by'));
        }

        return response()->json($sale->load(['items', 'payments']), 201);
    }

    public function void(Request $request, PosSale $sale, AdjustStockAction $adjustStock, RecognizePosSaleRevenueAction $revenue): JsonResponse
    {
        $user = $request->user();
        $vendor = Vendor::find($sale->vendor_id);

        if (! $vendor?->isOwner($user) && ! $user->hasVendorPermission($sale->vendor_id, 'void_sale')) {
            return response()->json(['message' => 'Insufficient permissions to void a sale.'], 403);
        }

        $request->validate([
            'reason' => 'required|string|min:'.RecordSaleReversalAction::MIN_VOID_REASON.'|max:255',
        ], [
            'reason.required' => 'Say why the sale is being voided.',
            'reason.min' => 'Say why the sale is being voided, in at least :min characters.',
        ]);

        if ($sale->status !== 'completed') {
            return response()->json(['message' => 'Only completed sales can be voided.'], 422);
        }

        DB::transaction(function () use ($sale, $adjustStock, $request, $revenue) {
            // Ordered by product id for the same reason the sale is: these locks
            // can deadlock against a concurrent sale otherwise, and voiding a run
            // of duplicates is exactly when several run at once.
            foreach ($sale->items->sortBy('product_id') as $item) {
                $adjustStock->execute(
                    productId: $item->product_id,
                    quantityChanged: $item->quantity,
                    transactionType: 'pos_void',
                    userId: $request->user()->id,
                    reference: $sale->reference,
                    description: "Void shop sale — {$item->product_name}",
                    // Back to the branch it was sold from. Without this the stock
                    // returns to the vendor's default store, so a sale voided at
                    // one branch quietly credits another.
                    store: $sale->store_id,
                );
            }

            // Written before the stock and revenue reversals are answered for,
            // so the record of who withdrew this sale exists even if a later
            // step in this transaction fails and takes them with it.
            app(RecordSaleReversalAction::class)->void(
                sale: $sale,
                actor: $request->user(),
                reason: trim($request->input('reason')),
            );

            $revenue->reverseForVoid($sale);

            // The goods never left, so the customer cannot still owe for them.
            app(ReverseCustomerDebtAction::class)->forVoid($sale);

            activity()->causedBy($request->user())
                ->performedOn($sale)
                ->tap(fn ($a) => $a->vendor_id = $sale->vendor_id)
                ->log("Voided sale {$sale->reference}");

        });

        return response()->json(['message' => 'Sale voided.']);
    }

    public function processReturn(Request $request, PosSale $sale, AdjustStockAction $adjustStock, RecognizePosSaleRevenueAction $revenue): JsonResponse
    {
        $user = $request->user();
        $vendor = Vendor::find($sale->vendor_id);

        if (! $vendor?->isOwner($user) && ! $user->hasVendorPermission($sale->vendor_id, 'process_return')) {
            return response()->json(['message' => 'Insufficient permissions to process a return.'], 403);
        }

        if ($sale->status === 'voided') {
            return response()->json(['message' => 'Voided sales cannot be returned.'], 422);
        }

        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => ['required', 'numeric', new QuantityStep($vendor)],
            'refund_method' => 'required|in:cash,card,bank_transfer,store_credit',
            'reason' => 'nullable|string|max:255',
        ]);

        $sale->loadMissing('items');

        // Sum quantities already returned for this sale, keyed by product_id
        $alreadyReturned = PosReturn::where('original_sale_id', $sale->id)
            ->get()
            ->flatMap(fn ($r) => collect($r->return_items))
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->sum('quantity'));

        // Validate every requested item before touching the DB
        foreach ($request->items as $item) {
            $saleItem = $sale->items->firstWhere('product_id', $item['product_id']);

            if (! $saleItem) {
                return response()->json([
                    'message' => "Product ID {$item['product_id']} was not part of the original sale.",
                ], 422);
            }

            $maxReturnable = Quantity::sub($saleItem->quantity, $alreadyReturned[$item['product_id']] ?? 0);

            if ($item['quantity'] > $maxReturnable) {
                return response()->json([
                    'message' => "Cannot return {$item['quantity']} of \"{$saleItem->product_name}\" — only {$maxReturnable} returnable.",
                ], 422);
            }
        }

        $exactRefunds = Quantity::allowsHalves($vendor);

        $return = DB::transaction(function () use ($request, $sale, $adjustStock, $alreadyReturned, $revenue, $exactRefunds) {
            $returnItems = [];
            $refundAmount = 0;

            foreach ($request->items as $item) {
                $saleItem = $sale->items->firstWhere('product_id', $item['product_id']);
                // A shop that sells halves refunds what the goods actually
                // cost, half price included; everyone else exactly as before.
                $itemTotal = $exactRefunds
                    ? self::exactRefund($saleItem, $alreadyReturned[$item['product_id']] ?? 0, $item['quantity'])
                    : $saleItem->unit_price * $item['quantity'];
                $refundAmount += $itemTotal;

                $returnItems[] = [
                    'product_id' => $item['product_id'],
                    'product_name' => $saleItem->product_name,
                    'quantity' => $item['quantity'],
                    'unit_price' => (float) $saleItem->unit_price,
                    'total' => $itemTotal,
                ];

                $adjustStock->execute(
                    productId: $item['product_id'],
                    quantityChanged: $item['quantity'],
                    transactionType: 'pos_return',
                    userId: $request->user()->id,
                    reference: $sale->reference,
                    description: "Return — {$saleItem->product_name} x{$item['quantity']}",
                    // Back onto the shelf it was sold from, as a void does.
                    // Without it the goods land in the vendor's default
                    // branch, and a count at the selling branch reads short.
                    store: $sale->store_id,
                );
            }

            $posReturn = PosReturn::create([
                'reference' => 'RET-'.strtoupper(Str::random(8)),
                'vendor_id' => $sale->vendor_id,
                'original_sale_id' => $sale->id,
                'cashier_id' => $request->user()->id,
                'customer_id' => $sale->customer_id,
                'return_items' => $returnItems,
                'refund_amount' => $refundAmount,
                'refund_method' => $request->refund_method,
                'reason' => $request->reason,
            ]);

            // Check if ALL items from the original sale have now been fully returned
            $totalReturned = $alreadyReturned->merge(
                collect($returnItems)->groupBy('product_id')->map(fn ($rows) => $rows->sum('quantity'))
            );

            $fullyReturned = $sale->items->every(
                fn ($i) => ($totalReturned[$i->product_id] ?? 0) >= $i->quantity
            );

            app(RecordSaleReversalAction::class)->forReturn(
                sale: $sale,
                actor: $request->user(),
                return: $posReturn,
                fullyReturned: $fullyReturned,
                reason: $request->reason,
            );

            $revenue->reverseForReturn($sale, $posReturn);

            // Same for goods handed back: whatever share of them was taken on
            // credit stops being owed. Without this the debt list would send
            // somebody to collect for a product sitting back on the shelf.
            app(ReverseCustomerDebtAction::class)->forReturn($sale, $posReturn);

            activity()->causedBy($request->user())
                ->performedOn($sale)
                ->withProperties(['refund_amount' => $refundAmount, 'reference' => $posReturn->reference])
                ->tap(fn ($a) => $a->vendor_id = $sale->vendor_id)
                ->log("Processed return {$posReturn->reference} for sale {$sale->reference}");

            return $posReturn;
        });

        return response()->json($return, 201);
    }

    public function findByReference(Request $request, string $reference): JsonResponse
    {
        $sale = PosSale::with('items')
            ->where('reference', $reference)
            ->where('vendor_id', $request->query('vendor_id'))
            ->firstOrFail();

        if ($sale->status === 'voided') {
            return response()->json(['message' => 'This sale has been voided and cannot be returned.'], 422);
        }

        if ($sale->status === 'refunded') {
            return response()->json(['message' => 'All items from this sale have already been returned.'], 422);
        }

        // Attach already-returned quantity to each item so the frontend can cap inputs
        $alreadyReturned = PosReturn::where('original_sale_id', $sale->id)
            ->get()
            ->flatMap(fn ($r) => collect($r->return_items))
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->sum('quantity'));

        $sale->items->each(function ($item) use ($alreadyReturned) {
            $returned = $alreadyReturned[$item->product_id] ?? 0;
            $item->returnable = $item->quantity - $returned;
            $item->returned = $returned;
        });

        // Filter out items that have nothing left to return
        $sale->setRelation('items', $sale->items->filter(fn ($i) => $i->returnable > 0)->values());

        if ($sale->items->isEmpty()) {
            return response()->json(['message' => 'All items from this sale have already been returned.'], 422);
        }

        return response()->json($sale);
    }

    // A cashier's own sales — used for the till's "Sales History" screen and
    // receipt reprints. Deliberately scoped to the authenticated cashier only,
    // not every sale for the vendor — that's the owner/manager's Sales Report.
    public function myHistory(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
        ]);

        $sales = PosSale::with(['items', 'payments', 'customer:id,name,phone'])
            ->where('vendor_id', $request->vendor_id)
            ->where('cashier_id', $request->user()->id)
            ->latest('completed_at')
            ->paginate(20);

        // Everything a reprint needs to match the first copy: the till builds
        // the receipt itself from this row, and these were the two lines it
        // could not otherwise name. The token (already a column) is what draws
        // the same QR as the original.
        $cashierName = $request->user()->name;
        $sales->getCollection()->each(fn (PosSale $sale) => $sale->setAttribute('cashier_name', $cashierName));

        return response()->json($sales);
    }

    // Manager approves a discount by verifying their PIN
    public function approveDiscount(Request $request, DiscountApproval $approvals): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'manager_pin' => 'required|string',
            'discount_amount' => 'required|numeric|min:0',
            'discount_type' => 'required|in:percentage,fixed',
            // The checkout the discount is for, and what was agreed: a percent
            // for a percentage, naira for a fixed amount. Sent by tills that
            // carry approval tokens; an older till sends neither and gets no
            // token, exactly as before.
            'offline_id' => 'nullable|string|max:64',
            'discount_value' => 'required_with:offline_id|nullable|numeric|min:0',
        ]);

        // Inventory managers are read straight off the pivot, the way
        // User::isSuperAdmin() does. whereHas('roles') put an unqualified
        // team_id against two tables that both have one, so the query failed
        // outright and every PIN was answered "invalid" — and Spatie's roles()
        // relation would also scope the pivot to whichever team happened to be
        // current, rather than to this vendor.
        $inventoryManagers = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)
            ->where('model_has_roles.team_id', $request->vendor_id)
            ->where('roles.name', 'inventory_manager')
            ->select('model_has_roles.model_id');

        $manager = User::whereNotNull('pos_pin')
            ->where(fn ($q) => $q
                ->whereHas('ownedVendors', fn ($q) => $q->where('vendors.id', $request->vendor_id))
                ->orWhereIn('id', $inventoryManagers)
            )
            ->get()
            ->first(fn ($u) => Hash::check($request->manager_pin, $u->pos_pin));

        if (! $manager) {
            return response()->json(['message' => 'Invalid manager PIN.'], 401);
        }

        $approval = $request->filled('offline_id')
            ? $approvals->issue(
                vendorId: (int) $request->vendor_id,
                checkoutId: $request->offline_id,
                approverId: $manager->id,
                type: $request->discount_type,
                value: (float) $request->discount_value,
            )
            : null;

        return response()->json([
            'approved' => true,
            'approved_by' => $manager->id,
            'approver' => $manager->name,
            'approval' => $approval['token'] ?? null,
            'expires_at' => $approval['expires_at'] ?? null,
        ]);
    }

    /**
     * A discount let through without a verified approval, from a till still on
     * a bundle built before approval tokens — see config pos.legacy_discount_until.
     * Logged so these sales can be found once the grace window closes.
     */
    public static function logUnverifiedDiscount(User $cashier, PosSale $sale, mixed $claimedApprover): void
    {
        activity()->causedBy($cashier)
            ->performedOn($sale)
            ->withProperties([
                'discount_amount' => (float) $sale->discount_amount,
                'claimed_discount_approved_by' => $claimedApprover,
            ])
            ->tap(fn ($a) => $a->vendor_id = $sale->vendor_id)
            ->log("Discount on sale {$sale->reference} accepted without a verified manager approval (till not yet updated)");
    }
}

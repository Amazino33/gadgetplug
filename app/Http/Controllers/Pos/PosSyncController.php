<?php

namespace App\Http\Controllers\Pos;

use App\Actions\Finance\RecognizePosSaleRevenueAction;
use App\Actions\Inventory\AdjustStockAction;
use App\Actions\Pos\ChargeCustomerDebtAction;
use App\Exceptions\BelowPriceFloor;
use App\Exceptions\InsufficientStock;
use App\Exceptions\TillBranchUnclear;
use App\Http\Controllers\Controller;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\Product;
use App\Models\Store;
use App\Models\Vendor;
use App\Services\Customers\SaleCustomer;
use App\Services\Inventory\NegativeStock;
use App\Services\Inventory\TillStore;
use App\Services\Pos\DiscountApproval;
use App\Services\Pos\PosPriceFloor;
use App\Services\Pos\SaleLineCosting;
use App\Services\Pos\SaleLineResolver;
use App\Services\Pos\SyncRejectionLog;
use App\Support\Pos\SaleTenders;
use App\Support\Pos\StuckReason;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PosSyncController extends Controller
{
    /**
     * Accept a batch of offline sales collected in IndexedDB and persist them.
     * Each sale carries a client-generated `offline_id` so we can deduplicate.
     */
    /**
     * When a queued sale was rung, as a UTC instant.
     *
     * The till sends its clock already corrected against this server's, as an
     * ISO instant. Converted to UTC here rather than handed to the model as a
     * string: Eloquent keeps a string's wall-clock digits and drops its offset,
     * so "10:00+01:00" would be stored as 10:00 UTC, an hour late.
     *
     * A sale cannot have been rung after it reached the server. One stamped in
     * the future came from a till whose clock runs fast, and is held to the
     * moment it arrived.
     */
    private static function soldAt(string $value): CarbonImmutable
    {
        $at = CarbonImmutable::parse($value)->utc();
        $now = CarbonImmutable::now('UTC');

        return $at->greaterThan($now) ? $now : $at;
    }

    /**
     * A queued sale's money worked out again from lines repriced at the
     * catalogue price: subtotal from the lines, the till's own cart discount,
     * and VAT at the rate the till charged (none if it charged none).
     */
    private static function repriced(array $payload, array $lines, Vendor $vendor): array
    {
        $subtotal = collect($lines)->sum(fn ($l) => $l['line_gross'] - (float) ($l['discount_amount'] ?? 0));
        $discount = (float) ($payload['discount_amount'] ?? 0);
        $vatRate = (float) ($payload['vat_amount'] ?? 0) > 0
            ? (float) ($payload['vat_rate'] ?? $vendor->pos_vat_rate ?? 7.5)
            : 0.0;
        $vat = round(($subtotal - $discount) * ($vatRate / 100), 2);

        return array_merge($payload, [
            'subtotal' => round($subtotal, 2),
            'vat_amount' => $vat,
            'total' => round($subtotal - $discount + $vat, 2),
        ]);
    }

    public function sync(Request $request, AdjustStockAction $adjustStock, PosPriceFloor $priceFloor): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'sales' => 'required|array',
            'sales.*.offline_id' => 'required|string|max:64',
            'sales.*.items' => 'required|array|min:1',
            'sales.*.payment_method' => 'required|in:cash,card,bank_transfer,split,debt',
            'sales.*.total' => 'required|numeric|min:0',
            'sales.*.vat_amount' => 'nullable|numeric|min:0',
            'sales.*.discount_amount' => 'nullable|numeric|min:0',
            // The manager's signed yes to the cart discount — see
            // DiscountApproval. The approver is read off it, never sent.
            'sales.*.discount_approval' => 'nullable|string|max:1024',
            'sales.*.amount_tendered' => 'nullable|numeric|min:0',
            'sales.*.completed_at' => 'required|date',
            // The till's own uncorrected clock at the same moment, kept only
            // for auditing. Absent from tills built before it was sent.
            'sales.*.device_recorded_at' => 'nullable|date',
            // Recorded by the till when the sale was rung. Absent only on a
            // sale queued before the till started recording them.
            'sales.*.store_id' => 'nullable|integer',
            'sales.*.cashier_id' => 'nullable|integer',
            // The refused sale this one was rung again to correct.
            'sales.*.replaces_offline_id' => 'nullable|string|max:100',
            // 'nullable' matters here even with 'required_if' present — see the
            // identical fix in PosSaleController::store() for why a present-but-
            // null 'payments' otherwise fails 'array'/'min' on every plain sale.
            'sales.*.payments' => 'nullable|required_if:sales.*.payment_method,split|array|min:2',
            'sales.*.payments.*.method' => 'required_if:sales.*.payment_method,split|in:cash,card,bank_transfer,debt',
            'sales.*.payments.*.amount' => 'required_if:sales.*.payment_method,split|numeric|min:0.01',
            'sales.*.payments.*.reference' => 'nullable|string|max:50',
        ]);

        $results = [];
        $vendor = Vendor::findOrFail($request->vendor_id);

        foreach ($request->sales as $payload) {
            // Skip if already synced: this vendor's sale with this checkout id.
            // A replay hands back the identity it was given the first time —
            // including the token, which is never rewritten — so a till that
            // missed the first response still learns the server id.
            if ($already = PosSale::findReplay($vendor->id, $payload['offline_id'])) {
                $results[] = self::duplicate($payload, $already);

                continue;
            }

            // The token printed on the customer's QR was minted on the till.
            // Absent (an older client): the model makes one, as it always has.
            // Present but malformed or already another sale's: refused for this
            // sale alone rather than failing the whole batch with it.
            $clientToken = $payload['public_token'] ?? null;

            if ($clientToken !== null && ! PosSale::isValidPublicToken($clientToken)) {
                $results[] = [
                    'offline_id' => $payload['offline_id'],
                    'status' => 'rejected',
                    'code' => StuckReason::OTHER,
                    'message' => 'This sale carries a malformed receipt token.',
                ];

                continue;
            }

            if ($clientToken !== null && PosSale::where('public_token', $clientToken)->exists()) {
                // Not this sale (its reference was not found above), so the
                // printed QR would open somebody else's receipt. Refused loudly
                // rather than quietly re-keyed: the paper is already in the
                // customer's hand and cannot be corrected.
                $results[] = [
                    'offline_id' => $payload['offline_id'],
                    'status' => 'rejected',
                    'code' => StuckReason::OTHER,
                    'message' => 'The receipt token on this sale already belongs to a different sale.',
                ];

                continue;
            }

            try {
                // Whoever rang the sale is who it belongs to. The till only
                // sends the signed-in cashier's own sales, so a different id
                // here means it was rung by someone else — recording it under
                // this login would put their takings in this cashier's drawer.
                $rungBy = $payload['cashier_id'] ?? null;

                if ($rungBy !== null && (int) $rungBy !== $request->user()->id) {
                    throw ValidationException::withMessages([
                        'cashier_id' => 'This sale was rung by another cashier. It will sync when they sign in on this till.',
                    ]);
                }

                // Against the total the till charged, before any repricing below:
                // that is what the customer paid.
                if ($payload['payment_method'] === 'split') {
                    SaleTenders::check($payload['payments'], (float) $payload['total']);
                }

                // Where the sale was rung, not where this till happens to be
                // signed in now — and never a guess.
                $storeId = TillStore::forSale(
                    $request->user(),
                    (int) $request->vendor_id,
                    isset($payload['store_id']) ? (int) $payload['store_id'] : null,
                );

                // Its own "sell below zero" setting, when it has one.
                $branch = Store::find($storeId);

                // The till enforces the floor before completing an offline
                // sale, so reaching here below it means the cached rules were
                // bypassed or tampered with. Re-checked on the pre-VAT goods
                // value, derived from the total so it holds whether or not the
                // client bothered to send a subtotal.
                // Lines sold in a unit become base quantities, from the
                // server's own unit records — the same resolver the counter
                // path uses. Lines without a unit pass through untouched.
                $resolver = app(SaleLineResolver::class);

                // Halves are taken from a shop that sells them now OR ever has.
                // A till may have rung ½ crate before the switch went off and
                // only found signal afterwards; its clock cannot say which came
                // first, so the sale is not dropped over it — only noted.
                $acceptHalves = Quantity::acceptsHalvesOnSync($vendor);
                $lines = $resolver->resolve($vendor, $payload['items'], $acceptHalves);

                if (! Quantity::allowsHalves($vendor) && collect($lines)->contains(fn ($l) => ! Quantity::isWhole($l['unit_qty'] ?? $l['quantity']))) {
                    Log::warning('Offline sale with half quantities synced after the vendor turned halves off.', [
                        'vendor_id' => $vendor->id,
                        'offline_id' => $payload['offline_id'] ?? null,
                    ]);
                }
                $products = $resolver->products();

                // The vendor does not allow price changes and this till sent
                // other prices: the lines are at the catalogue price now, so
                // the sale's money is worked out again from them rather than
                // taken from the till.
                if (collect($lines)->contains('price_forced', true)) {
                    $payload = self::repriced($payload, $lines, $vendor);
                }

                $priceFloor->guard(
                    $vendor,
                    $lines,
                    (float) $payload['total'] - (float) ($payload['vat_amount'] ?? 0),
                );

                // Checked against when the sale was rung, not when it synced: an
                // approval given just before the till lost its signal still
                // covers the sale it was given for.
                $discountApprovedBy = app(DiscountApproval::class)->approverFor(
                    vendorId: $vendor->id,
                    checkoutId: $payload['offline_id'],
                    tokenSent: array_key_exists('discount_approval', $payload),
                    token: $payload['discount_approval'] ?? null,
                    discount: (float) ($payload['discount_amount'] ?? 0),
                    subtotal: collect($lines)->sum(fn ($l) => $l['line_gross'] - (float) ($l['discount_amount'] ?? 0)),
                    soldAt: self::soldAt($payload['completed_at']),
                );

                // The goods left on credit, perhaps before the shop switched it
                // off, so the debt is kept rather than lost. Only noted.
                if (! ($vendor->pos_debt_enabled ?? true) && SaleTenders::hasDebt($payload['payment_method'], $payload['payments'] ?? null)) {
                    Log::warning('A credit sale synced from a shop that has credit switched off.', [
                        'vendor_id' => $vendor->id,
                        'offline_id' => $payload['offline_id'],
                    ]);
                }

                // Whose sale it is: a customer the shop has, or one added on
                // the till with no signal. Never a reason to refuse the sale.
                $payload['customer_id'] = SaleCustomer::for($vendor, $payload);

                $savedSale = null;

                DB::transaction(function () use ($payload, $request, $adjustStock, $discountApprovedBy, $storeId, $branch, $lines, $products, $vendor, $clientToken, &$savedSale) {
                    $sale = PosSale::create([
                        'public_token' => $clientToken,
                        'reference' => PosSale::referenceFor($payload['offline_id']),
                        'offline_id' => $payload['offline_id'],
                        'discount_approved_by' => $discountApprovedBy,
                        'vendor_id' => $request->vendor_id,
                        'store_id' => $storeId,
                        'pos_session_id' => null,
                        'cashier_id' => $request->user()->id,
                        'customer_id' => $payload['customer_id'] ?? null,
                        'subtotal' => $payload['subtotal'] ?? $payload['total'],
                        'discount_amount' => $payload['discount_amount'] ?? 0,
                        'vat_amount' => $payload['vat_amount'] ?? 0,
                        'total' => $payload['total'],
                        'payment_method' => $payload['payment_method'],
                        'amount_tendered' => $payload['amount_tendered'] ?? $payload['total'],
                        'change_given' => max(0, ($payload['amount_tendered'] ?? 0) - $payload['total']),
                        'bank_transfer_reference' => $payload['bank_transfer_reference'] ?? null,
                        'status' => 'completed',
                        'synced' => true,
                        'synced_at' => now(),
                        'completed_at' => self::soldAt($payload['completed_at']),
                        'client_recorded_at' => CarbonImmutable::parse(
                            $payload['device_recorded_at'] ?? $payload['completed_at'],
                        )->utc(),
                    ]);

                    $savedSale = $sale;

                    if ($payload['payment_method'] === 'split') {
                        foreach ($payload['payments'] as $p) {
                            PosSalePayment::create([
                                'pos_sale_id' => $sale->id,
                                'method' => $p['method'],
                                'amount' => $p['amount'],
                                'reference' => $p['reference'] ?? null,
                            ]);
                        }
                    }

                    // Same rule as the online path: a wholly-credit sale still
                    // writes its tender row, so the charge is read identically
                    // whichever route the sale arrived by.
                    if ($payload['payment_method'] === 'debt') {
                        PosSalePayment::create([
                            'pos_sale_id' => $sale->id,
                            'method' => 'debt',
                            'amount' => $payload['total'],
                            'reference' => null,
                        ]);
                    }

                    // The charge posts on sync, not at the till — an offline
                    // credit sale carries its debt with it and lands the moment
                    // it reaches the server, dated when it was actually rung up.
                    app(ChargeCustomerDebtAction::class)->execute($sale, $payload['customer'] ?? null);

                    // Revenue, which this path never recognised at all. A sale
                    // rung up offline banked no money when it finally uploaded,
                    // so cash taken with no signal simply never reached the
                    // accounts — the debt half of the picture was being built on
                    // a cash half that was missing. The same action the online
                    // path uses, so a synced sale is recognised exactly as a
                    // counter one: the collected tenders only, with any debt
                    // slice deferred until it is repaid.
                    app(RecognizePosSaleRevenueAction::class)->execute($sale);

                    // Best available cost for a sale that happened offline: the
                    // product's cost now. The true cost at the time of the
                    // offline sale isn't recoverable, but recording today's is
                    // closer than leaving it blank for an already-completed sale.
                    $costPrices = Product::whereIn('id', collect($lines)->pluck('product_id'))
                        ->pluck('cost_price', 'id');

                    foreach ($lines as $item) {
                        $saleItem = PosSaleItem::create([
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
                            'discount_amount' => $item['discount_amount'] ?? 0,
                            // A line from a till without units keeps the total
                            // it sent, exactly as before. A unit line's money is
                            // the unit price times the units sold.
                            'total' => $item['product_unit_id'] || $item['price_forced']
                                ? $item['line_gross'] - (float) ($item['discount_amount'] ?? 0)
                                : $item['total'],
                        ]);

                        $product = $products->get((int) $item['product_id']);

                        $ledger = $adjustStock->execute(
                            productId: $item['product_id'],
                            quantityChanged: -$item['quantity'],
                            transactionType: 'pos_sale',
                            userId: $request->user()->id,
                            reference: $sale->reference,
                            description: PosSaleController::stockDescription('Offline shop sale sync', $item),
                            store: $sale->store_id,
                            allowNegative: $product ? NegativeStock::allowed($product, $vendor, $branch) : false,
                            // The goods left at the till's time, not when it
                            // reached signal. A stock take counting the shelf
                            // in between depends on knowing which side of the
                            // count this sale fell. A till clock running fast
                            // is held to now: nothing leaves the shelf later
                            // than the moment the sale reached the server.
                            occurredAt: $sale->completed_at?->isFuture() ? now() : $sale->completed_at,
                        );

                        if ($adjustStock->lastShortfall > 0) {
                            $saleItem->update(PosSaleController::estimatedCost($item, $costPrices[$item['product_id']] ?? null, $ledger?->cost_total));
                        } elseif ($ledger?->cost_total !== null) {
                            // What these units really cost, from the batches
                            // they left — as the counter sale has always
                            // recorded. This path never did, so every synced
                            // sale was costed at the product's cost instead.
                            $saleItem->update([
                                'cost_total' => $ledger->cost_total,
                                'cost_estimated' => $adjustStock->lastUncostedUnits > 0,
                            ]);
                        }
                    }

                    // What each line earned, saved once so every report reads
                    // the same figures — see SaleLineCosting.
                    SaleLineCosting::stamp($sale);
                });

                if ($discountApprovedBy === null && (float) $savedSale->discount_amount > 0) {
                    PosSaleController::logUnverifiedDiscount($request->user(), $savedSale, $payload['discount_approved_by'] ?? null);
                }

                $results[] = [
                    'offline_id' => $payload['offline_id'],
                    'status' => 'synced',
                    'reference' => $savedSale?->reference,
                    'id' => $savedSale?->id,
                    'public_token' => $savedSale?->public_token,
                ];
            } catch (UniqueConstraintViolationException $e) {
                // The same checkout arrived twice at once — two tabs, or a retry
                // racing its original — and the other copy saved first.
                $results[] = ($already = PosSale::findReplay($vendor->id, $payload['offline_id']))
                    ? self::duplicate($payload, $already)
                    : self::broke($payload, $e);
            } catch (TillBranchUnclear $e) {
                // Understood and refused, like a validation failure: sending it
                // again unchanged would only be refused again.
                $results[] = [
                    'offline_id' => $payload['offline_id'],
                    'status' => 'rejected',
                    'code' => StuckReason::BRANCH,
                    'message' => $e->getMessage(),
                ];
            } catch (InsufficientStock $e) {
                $results[] = [
                    'offline_id' => $payload['offline_id'],
                    'status' => 'error',
                    'code' => StuckReason::STOCK,
                    'message' => $e->getMessage(),
                ];
            } catch (ValidationException $e) {
                // Reported separately from a crash: this sale was understood
                // and refused, and the goods are already off the shelf, so it
                // needs a human to reconcile rather than a blind retry.
                $results[] = [
                    'offline_id' => $payload['offline_id'],
                    'status' => 'rejected',
                    'code' => match (true) {
                        $e instanceof BelowPriceFloor => StuckReason::PRICE,
                        $e->validator->errors()->has('cashier_id') => StuckReason::CASHIER,
                        default => StuckReason::OTHER,
                    },
                    'message' => $e->validator->errors()->first(),
                ];
            } catch (\Throwable $e) {
                $results[] = self::broke($payload, $e);
            }
        }

        $this->remember($request, (int) $vendor->id, $results);

        return response()->json(['results' => $results]);
    }

    /**
     * Something failed that is not about this sale's own details: a busy
     * database, most likely. The till tries again by itself, and the cashier
     * is never shown the technical message; it goes to the log.
     */
    private static function broke(array $payload, \Throwable $e): array
    {
        report($e);

        return [
            'offline_id' => $payload['offline_id'],
            'status' => 'error',
            'code' => StuckReason::SERVER,
            'message' => 'The server had a problem saving this sale.',
        ];
    }

    /** The answer to a sale that is already on the server. */
    private static function duplicate(array $payload, PosSale $sale): array
    {
        return [
            'offline_id' => $payload['offline_id'],
            'status' => 'duplicate',
            'id' => $sale->id,
            'public_token' => $sale->public_token,
        ];
    }

    /**
     * Keep the server's own record of what it refused, and of a refused sale
     * that later got in. Done once over the results rather than at each of the
     * refusal sites above, so a new refusal path cannot forget to be logged.
     *
     * @param  list<array<string, mixed>>  $results
     */
    private function remember(Request $request, int $vendorId, array $results): void
    {
        $log = app(SyncRejectionLog::class);
        $payloads = collect($request->input('sales', []))->keyBy('offline_id');

        foreach ($results as $result) {
            $offlineId = (string) ($result['offline_id'] ?? '');

            match ($result['status'] ?? null) {
                'rejected', 'error' => $log->record(
                    $request,
                    $vendorId,
                    (array) ($payloads[$offlineId] ?? ['offline_id' => $offlineId]),
                    (string) $result['status'],
                    isset($result['message']) ? (string) $result['message'] : null,
                    isset($result['code']) ? (string) $result['code'] : null,
                ),
                // The sale it was rung again to correct is no longer missing either.
                'synced', 'duplicate' => $log->resolved(
                    $vendorId,
                    array_values(array_filter([$offlineId, $payloads[$offlineId]['replaces_offline_id'] ?? null])),
                    isset($result['id']) ? (int) $result['id'] : null,
                ),
                default => null,
            };
        }
    }
}

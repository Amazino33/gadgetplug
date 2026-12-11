<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\ProductUnit;

/**
 * Writes product_price_history whenever a product's cost or a selling price
 * changes, from Product and ProductUnit's own update events — so the form,
 * the quick pop-up, the bulk price page, purchases and the importer are all
 * covered without each having to remember.
 *
 * Callers that know WHY the price moved say so with during():
 *
 *     PriceHistoryRecorder::during('purchase', $procurement->reference, fn () => …);
 *
 * Anything else is recorded as an 'edit'.
 */
final class PriceHistoryRecorder
{
    public const SOURCES = ['purchase', 'edit', 'change_price', 'import', 'other'];

    private static ?string $source = null;

    private static ?string $reference = null;

    /**
     * Runs $callback with every price change inside it put down to $source.
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function during(string $source, ?string $reference, callable $callback): mixed
    {
        [$previousSource, $previousReference] = [self::$source, self::$reference];
        [self::$source, self::$reference] = [$source, $reference];

        try {
            return $callback();
        } finally {
            [self::$source, self::$reference] = [$previousSource, $previousReference];
        }
    }

    /** The product's own cost, retail and wholesale price (its base unit). */
    public static function productUpdated(Product $product): void
    {
        $cost = $product->wasChanged('cost_price');
        $price = $product->wasChanged('price') || $product->wasChanged('wholesale_price');

        if (! $cost && ! $price) {
            return;
        }

        $raw = $product->getAttributes();
        $old = $product->getRawOriginal();

        self::write($product->vendor_id, $product->id, null, $product->base_unit ?: 'Piece', 1, [
            'old_cost'            => $old['cost_price'] ?? null,
            'new_cost'            => $raw['cost_price'] ?? null,
            'old_price'           => $old['price'] ?? null,
            'new_price'           => $raw['price'] ?? null,
            'old_wholesale_price' => $old['wholesale_price'] ?? null,
            'new_wholesale_price' => $raw['wholesale_price'] ?? null,
            'cost_changed'        => $cost,
            'price_changed'       => $price,
        ]);
    }

    /** A bigger unit's (crate, half crate, pack) own prices. */
    public static function unitUpdated(ProductUnit $unit): void
    {
        // The base unit only mirrors the product, whose change is already
        // recorded by productUpdated().
        if ($unit->is_base || (! $unit->wasChanged('price') && ! $unit->wasChanged('wholesale_price'))) {
            return;
        }

        $old = $unit->getRawOriginal();
        $vendorId = $unit->vendor_id ?? Product::whereKey($unit->product_id)->value('vendor_id');

        self::write((int) $vendorId, (int) $unit->product_id, $unit->id, $unit->name, max(1, (int) $unit->conversion_factor), [
            'old_price'           => $old['price'] ?? null,
            'new_price'           => $unit->getAttributes()['price'] ?? null,
            'old_wholesale_price' => $old['wholesale_price'] ?? null,
            'new_wholesale_price' => $unit->getAttributes()['wholesale_price'] ?? null,
            'cost_changed'        => false,
            'price_changed'       => true,
        ]);
    }

    private static function write(int $vendorId, int $productId, ?int $unitId, string $unitName, int $factor, array $values): void
    {
        ProductPriceHistory::create($values + [
            'vendor_id'         => $vendorId,
            'product_id'        => $productId,
            'product_unit_id'   => $unitId,
            'unit_name'         => mb_substr($unitName, 0, 64),
            'conversion_factor' => $factor,
            'source'            => self::$source ?? 'edit',
            'reference'         => self::$reference,
            'user_id'           => auth()->id(),
            'changed_at'        => now(),
        ]);
    }
}

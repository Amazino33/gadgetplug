<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;

/**
 * Puts barcode and selling-unit changes on the product's own activity log, so
 * the product page's History tab can show them beside the product's own edits.
 *
 * Written from ProductBarcode's and ProductUnit's model events, so the form,
 * the quick pop-up, purchases, Stock Take and the importer are all covered.
 *
 * The main barcode's mirror row in product_barcodes is left out: a change to
 * products.barcode is already on the log as the product's own edit.
 */
final class ProductActivityLog
{
    public const BARCODE_EVENTS = ['barcode_added', 'barcode_changed', 'barcode_removed'];

    public const UNIT_EVENTS = ['unit_added', 'unit_changed', 'unit_removed'];

    public static function barcode(ProductBarcode $barcode, string $event): void
    {
        $product = Product::withoutGlobalScopes()->find($barcode->product_id);

        if (! $product || self::isMainBarcodeMirror($barcode, $product, $event)) {
            return;
        }

        $unit = $barcode->product_unit_id
            ? ProductUnit::whereKey($barcode->product_unit_id)->value('name')
            : null;

        $properties = [
            'barcode_id' => $barcode->id,
            'barcode'    => $barcode->barcode,
            'unit'       => $unit,
        ];

        if ($event === 'barcode_changed') {
            $properties['old_barcode'] = $barcode->getOriginal('barcode');
        }

        $text = match ($event) {
            'barcode_added'   => 'Barcode added',
            'barcode_changed' => 'Barcode changed',
            default           => 'Barcode removed',
        };

        self::write($product, $event, $properties, $text);
    }

    public static function unit(ProductUnit $unit, string $event): void
    {
        // The base unit only mirrors the product, whose own edits are logged.
        if ($unit->is_base) {
            return;
        }

        $product = Product::withoutGlobalScopes()->find($unit->product_id);

        if (! $product) {
            return;
        }

        $properties = [
            'unit_id'           => $unit->id,
            'unit'              => $unit->name,
            'conversion_factor' => (int) $unit->conversion_factor,
        ];

        if ($event === 'unit_changed') {
            $changes = [];

            foreach (['name', 'conversion_factor', 'is_active'] as $field) {
                if ($unit->wasChanged($field)) {
                    $changes[$field] = [$unit->getOriginal($field), $unit->getAttribute($field)];
                }
            }

            if ($changes === []) {
                return;
            }

            $properties['changes'] = $changes;
        }

        $text = match ($event) {
            'unit_added'   => 'Selling unit added',
            'unit_changed' => 'Selling unit changed',
            default        => 'Selling unit removed',
        };

        self::write($product, $event, $properties, $text);
    }

    private static function isMainBarcodeMirror(ProductBarcode $barcode, Product $product, string $event): bool
    {
        if ($barcode->product_unit_id !== null) {
            return false;
        }

        $main = trim((string) $product->getRawOriginal('barcode'));

        return $main !== '' && $barcode->barcode === $main && $event !== 'barcode_changed';
    }

    private static function write(Product $product, string $event, array $properties, string $text): void
    {
        activity()
            ->performedOn($product)
            ->causedBy(auth()->user())
            ->event($event)
            ->withProperties($properties)
            ->log($text);
    }
}

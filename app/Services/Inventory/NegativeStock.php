<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\Store;
use App\Models\Vendor;

/**
 * Whether a product may be sold below zero stock.
 *
 * Most specific wins: the product's own override, then the branch's setting,
 * then the shop's. Every level defaults to "no answer" except the shop, which
 * defaults to "no" — how every shop behaved before the setting existed.
 *
 * The branch is the one the sale is leaving from. Leave it out and the branch
 * level is skipped, which is the old shop-wide answer.
 */
final class NegativeStock
{
    public static function allowed(Product $product, ?Vendor $vendor = null, Store|int|null $store = null): bool
    {
        if ($product->negative_stock_override !== null) {
            return (bool) $product->negative_stock_override;
        }

        $vendor ??= $product->relationLoaded('vendor') ? $product->vendor : Vendor::find($product->vendor_id);

        return self::atBranch($vendor, $store);
    }

    /**
     * The answer for a product with no override of its own: the branch's
     * setting when it has one, otherwise the shop's.
     */
    public static function atBranch(?Vendor $vendor, Store|int|null $store = null): bool
    {
        $branch = self::branchSetting($store);

        if ($branch !== null) {
            return $branch;
        }

        return (bool) ($vendor?->allow_negative_stock ?? false);
    }

    private static function branchSetting(Store|int|null $store): ?bool
    {
        if ($store === null) {
            return null;
        }

        $value = $store instanceof Store
            ? $store->allow_negative_stock
            : Store::whereKey($store)->value('allow_negative_stock');

        return $value === null ? null : (bool) $value;
    }
}

<?php

namespace App\Support;

use App\Models\User;
use App\Models\Vendor;
use App\Support\Auth\SecurityLog;

/**
 * Every product file taken out of a shop, written into its Activity Log, so
 * an owner can answer "who took a copy of my products and prices, and when?"
 *
 * Kept under log name 'exports', which is what the Activity Log's "Product
 * exports only" filter looks for.
 */
class ProductExportLog
{
    public const LOG_NAME = 'exports';

    /**
     * @param  array<string, string>  $only  what the export was narrowed to, in plain words
     */
    public static function record(Vendor $vendor, ?User $by, int $products, string $format, array $only = []): void
    {
        $properties = array_filter([
            'products' => $products,
            'file' => $format === 'xlsx' ? 'Excel' : 'CSV',
            ...$only,
            'ip' => request()?->ip(),
            'device' => SecurityLog::device(request()?->userAgent()),
        ], fn ($value) => filled($value));

        activity(self::LOG_NAME)
            ->event('products_exported')
            ->performedOn($vendor)
            ->causedBy($by)
            ->withProperties($properties)
            ->tap(function ($activity) use ($vendor) {
                $activity->vendor_id = $vendor->id;
            })
            ->log('Exported '.number_format($products).' '.($products === 1 ? 'product' : 'products'));
    }
}

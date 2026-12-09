<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

// One physical location belonging to a vendor. The vendor remains the tenant
// and the permissions team; a store never becomes either. Access to a store is
// a narrowing of vendor membership, held in store_user.
//
// Scoping follows the convention products already set: a plain vendor_id
// filter, applied deliberately at every call site. No global scope — the
// codebase has none, and adding one here would make this the only model in the
// app whose queries silently mean something different from what they say.

class Store extends Model
{
    use HasSlug, LogsActivity;

    protected $guarded = [];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        // null = follow the shop's setting. See NegativeStock.
        'allow_negative_stock' => 'boolean',
    ];

    // Per-vendor uniqueness via extraScope, exactly as Product does it: two
    // vendors may both call a store "Main Store" without either one's slug
    // being pushed to "main-store-2" by the other's existence.
    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->slugsShouldBeNoLongerThan(80)
            ->doNotGenerateSlugsOnUpdate()
            ->extraScope(fn ($builder) => $builder->where('vendor_id', $this->vendor_id));
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'store_user')
            ->withTimestamps();
    }

    public function productStocks(): HasMany
    {
        return $this->hasMany(ProductStoreStock::class);
    }

    public function productStoreStocks(): HasMany
    {
        return $this->hasMany(ProductStoreStock::class);
    }

    public function posSessions(): HasMany
    {
        return $this->hasMany(PosSession::class);
    }

    public function posSales(): HasMany
    {
        return $this->hasMany(PosSale::class);
    }

    public function orders()
    {
        return Order::query()->whereHas('items.storeAllocations', fn ($q) => $q->where('store_id', $this->id));
    }

    public function aisles(): HasMany
    {
        return $this->hasMany(Aisle::class);
    }

    public function stockTakes(): HasMany
    {
        return $this->hasMany(StockTake::class);
    }

    public function orderItemAllocations(): HasMany
    {
        return $this->hasMany(OrderItemStoreAllocation::class);
    }

    /**
     * Whether stock is currently held for orders at this store.
     *
     * product_store_stock.reserved is the authority, not the allocation rows:
     * allocations survive dispatch and only disappear on release, so they
     * describe history as much as obligation. `reserved` is the live figure
     * dispatch and release actually act on, and therefore the exact thing that
     * would be mis-split if the default moved out from under it.
     */
    public function hasOutstandingReservations(): bool
    {
        return $this->productStocks()->where('reserved', '>', 0)->exists();
    }

    /**
     * Make this the vendor's fallback branch, clearing the previous one in the
     * same transaction so the invariant "exactly one default" is never briefly
     * false — a read landing between two separate writes would otherwise see
     * either no default or two.
     */
    public function makeDefault(): void
    {
        DB::transaction(function () {
            static::query()
                ->where('vendor_id', $this->vendor_id)
                ->where('id', '!=', $this->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $this->forceFill(['is_default' => true])->save();
        });
    }

    /**
     * Whether any staff member has been active in this store within the last 5 minutes.
     */
    public function isOnline(): bool
    {
        return DB::table('store_user')
            ->where('store_id', $this->id)
            ->where('last_active_at', '>=', now()->subMinutes(5))
            ->exists();
    }

    public function scopeForVendor(Builder $query, int $vendorId): Builder
    {
        return $query->where('vendor_id', $vendorId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'is_default', 'is_active', 'address', 'phone', 'allow_negative_stock'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn (string $event) => 'Store '.$event);
    }
}

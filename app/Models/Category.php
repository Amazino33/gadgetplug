<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Category extends Model implements HasMedia
{
    use HasSlug, InteractsWithMedia, LogsActivity;

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
        'show_on_home' => 'boolean',
        'sort' => 'integer',
    ];

    // Two levels only, in a shop and in the market alike. Every category that
    // existed before sub-categories is a top-level one (parent_id null), so
    // anything reading the flat list is unchanged. A child cannot have children, and a parent cannot become one.
    protected static function booted(): void
    {
        // A shop's new category goes where shoppers would look for it: under the
        // shared category of the same name, else wherever its parent goes.
        static::creating(function (Category $category) {
            if ($category->vendor_id === null || $category->market_category_id !== null) {
                return;
            }

            $category->market_category_id = static::market()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $category->name))])
                ->orderBy('id')->value('id')
                ?? ($category->parent_id ? static::whereKey($category->parent_id)->value('market_category_id') : null);
        });

        // Its products move with it on the website.
        static::updated(function (Category $category) {
            if ($category->vendor_id !== null && $category->wasChanged('market_category_id') && $category->market_category_id !== null) {
                $category->products()->update(['market_category_id' => $category->market_category_id, 'updated_at' => now()]);
            }
        });

        static::saving(function (Category $category) {
            if ($category->parent_id === null) {
                return;
            }

            if ((int) $category->parent_id === (int) $category->id) {
                throw new \InvalidArgumentException('A category cannot be its own parent.');
            }

            $parent = static::whereKey($category->parent_id)->first(['id', 'parent_id', 'vendor_id']);

            // A shop's sub-category sits under one of that shop's own categories;
            // a market sub-category under a market one. Never across the two.
            if ($parent !== null && (int) $parent->vendor_id !== (int) $category->vendor_id) {
                throw new \InvalidArgumentException('Choose a parent category from the same shop.');
            }

            if ($parent?->parent_id !== null) {
                throw new \InvalidArgumentException('Sub-categories go one level deep: choose a top-level category as the parent.');
            }

            if ($category->exists && static::where('parent_id', $category->id)->exists()) {
                throw new \InvalidArgumentException('This category has sub-categories, so it must stay top-level.');
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'parent_id', 'market_category_id', 'icon', 'sort', 'show_on_home', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** The shop that owns this category. NULL means a shared website category. */
    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    /** On a shop's copy: the market category it came from (its products' website category). */
    public function marketCategory()
    {
        return $this->belongsTo(Category::class, 'market_category_id');
    }

    /** One shop's own categories. */
    public function scopeForShop($query, Vendor|int $vendor)
    {
        return $query->where('categories.vendor_id', $vendor instanceof Vendor ? $vendor->getKey() : $vendor);
    }

    /** The shared list the website, affiliate rates and reseller discounts use. */
    public function scopeMarket($query)
    {
        return $query->whereNull('categories.vendor_id');
    }

    public function isMarket(): bool
    {
        return $this->vendor_id === null;
    }

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('sort')->orderBy('name');
    }

    public function scopeTopLevel($query)
    {
        return $query->whereNull('parent_id');
    }

    /** "Groceries › Drinks" for a sub-category, the name alone otherwise. */
    public function pathName(): string
    {
        return $this->parent ? $this->parent->name.' › '.$this->name : $this->name;
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->slugsShouldBeNoLongerThan(80)
            ->doNotGenerateSlugsOnUpdate();
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** A shop category's products. */
    public function products()
    {
        return $this->hasMany(Product::class);
    }

    /** A market category's products: everything the website lists under it. */
    public function marketProducts()
    {
        return $this->hasMany(Product::class, 'market_category_id');
    }

    // Optional, curated by an admin — the storefront falls back to a real
    // product photo from this category when nothing's been uploaded here,
    // so the trending grid never depends on this being filled in first.
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('category-image')
            ->useDisk('public')
            ->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->fit(Fit::Crop, 300, 300)
            ->quality(90)
            ->sharpen(10)
            ->nonQueued();
    }
}

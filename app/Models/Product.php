<?php

namespace App\Models;

use App\Casts\AsQuantity;
use App\Services\Categories\ShopCategories;
use App\Services\FreePlan\FreePlanLimits;
use App\Services\Products\PriceHistoryRecorder;
use App\Services\Products\SkuGenerator;
use App\Services\VendorLink\LinkedPricing;
use App\Services\VendorLink\SupplierCatalogue;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Product extends Model implements HasMedia
{
    use HasSlug, InteractsWithMedia, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'online_name', 'meta_description', 'sku', 'barcode', 'brand', 'price', 'cost_price', 'stock_quantity', 'status', 'category_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $activity->vendor_id = $this->vendor_id;
    }

    protected $guarded = [];

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            // The online name when there is one: it is what customers search
            // for. Later changes to it re-slug in ProductObserver (old URLs
            // 301); changes to the internal name never touch the slug.
            ->generateSlugsFrom(fn (self $product) => filled($product->online_name) ? $product->online_name : $product->name)
            ->saveSlugsTo('slug')
            ->slugsShouldBeNoLongerThan(80)
            ->doNotGenerateSlugsOnUpdate()
            ->extraScope(fn ($builder) => $builder->where('vendor_id', $this->vendor_id));
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Resolve a product URL to one a customer can actually be shown.
     *
     * Slugs are unique PER VENDOR — getSlugOptions() scopes uniqueness with
     * extraScope(vendor_id) — but route binding is global, so two vendors
     * holding the same slug means Laravel's default lookup takes whichever row
     * comes first, which is simply the lowest id.
     *
     * That silently broke resold listings: a VendorLink listing carries the
     * same name, and therefore the same slug, as the supplier product it was
     * published from. The supplier's shop is hidden from the marketplace, so
     * the URL resolved to HIS row and the detail page refused it with a 404 —
     * while the reseller's listing sat there in stock and reachable by nobody.
     *
     * Preferring a marketplace-visible row fixes that, and also fixes the older
     * latent case it shares a cause with: any two vendors selling an
     * identically-named product collide the same way.
     *
     * Falls back to the plain lookup so nothing that used to resolve stops
     * resolving — an unpublished or hidden product still reaches the page and
     * is refused there, which is where that decision already lives.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        $field ??= $this->getRouteKeyName();

        $product = static::query()->where($field, $value)->visibleOnline()->first()
            ?? static::query()->where($field, $value)->first();

        // A slug a product used to have: answer with a permanent redirect to
        // where it lives now, keeping any query string. Only for slug URLs —
        // the feed's id-bound routes never redirect.
        if ($product === null && $field === 'slug' && ($moved = self::movedFromSlug((string) $value)) !== null) {
            $query = request()->getQueryString();

            throw new HttpResponseException(
                redirect()->to(route('product.show', $moved->slug).($query ? '?'.$query : ''), 301)
            );
        }

        return $product;
    }

    /**
     * The product a slug points at — today's slug first, then one it used to
     * have — for links that carry a slug outside route binding, like an
     * affiliate's /r/{code}?to= deep link handed out before a rename.
     */
    public static function findBySlug(string $slug): ?self
    {
        return static::query()->where('slug', $slug)->first() ?? self::movedFromSlug($slug);
    }

    /** The product that used to live at this slug, preferring one customers can see. */
    private static function movedFromSlug(string $slug): ?self
    {
        $ids = ProductSlugRedirect::where('old_slug', $slug)->latest('id')->pluck('product_id');

        if ($ids->isEmpty()) {
            return null;
        }

        return static::query()->whereKey($ids)->visibleOnline()->first()
            ?? static::query()->whereKey($ids->first())->first();
    }

    public function slugRedirects(): HasMany
    {
        return $this->hasMany(ProductSlugRedirect::class);
    }

    /**
     * The slug this product's online name produces: the same shape the slug
     * package makes (max 80, kebab-case), unique within the vendor — slugs are
     * unique per vendor, not globally — with -1, -2 … on a collision.
     */
    public function slugFromOnlineName(): string
    {
        $base = Str::limit(Str::slug((string) $this->online_name), 80, '');
        $slug = $base;
        $suffix = 1;

        while (static::query()
            ->where('vendor_id', $this->vendor_id)
            ->where('slug', $slug)
            ->whereKeyNot($this->getKey())
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    protected $casts = [
        'price' => 'decimal:2',
        'cost_price' => 'decimal:2',
        'has_custom_price' => 'boolean',
        'allow_pos_price_override' => 'boolean',
        'specifications' => 'array',
        'stock_quantity' => AsQuantity::class,
        'reserved_stock' => AsQuantity::class,
        'is_service' => 'boolean',
        'track_serial' => 'boolean',
        'reorder_point' => 'integer',
        'preferred_quantity' => 'integer',
        'published_at' => 'datetime',
        'unpublish_at' => 'datetime',
        'wholesale_price' => 'decimal:2',
        'half_price' => 'decimal:2',
        'negative_stock_override' => 'boolean',
    ];

    /** True while the SKU on this instance was made by SkuGenerator, so a clash can be retried. */
    private bool $skuWasGenerated = false;

    protected static function booted(): void
    {
        // The free plan's product cap, held here so no path that creates a
        // product (form, import, duplicate) can step past it. Paid vendors
        // are never limited.
        static::creating(function (Product $product) {
            FreePlanLimits::assertCanAddProduct($product->vendor_id);
        });

        // A product always sits in a category its own shop owns. Handed a
        // market category or another shop's (an older code path, a linked
        // listing), it takes the shop's copy of it instead. Its website category
        // follows: a shop's copy remembers the market category it came from;
        // one the shop made itself leaves the website category for the admin.
        static::saving(function (Product $product) {
            if ($product->category_id === null || $product->vendor_id === null
                || ! ($product->isDirty('category_id') || $product->isDirty('vendor_id') || $product->market_category_id === null)) {
                return;
            }

            $category = Category::whereKey($product->category_id)->first(['id', 'vendor_id', 'market_category_id']);

            if ($category === null) {
                return;
            }

            if ((int) $category->vendor_id !== (int) $product->vendor_id) {
                $market = $category->vendor_id === null ? $category->id : $category->market_category_id;
                $product->category_id = app(ShopCategories::class)->intoShop($category->id, (int) $product->vendor_id);
            } else {
                $market = $category->market_category_id;
            }

            if ($market !== null) {
                $product->market_category_id = $market;
            }
        });

        // Every product ends up with a SKU. Filled in when blank - on create,
        // and on any later save that blanked it - rather than only in the form,
        // because imports, seeders and linked listings create products too.
        static::saving(function (Product $product) {
            if (blank($product->sku)) {
                $generator = app(SkuGenerator::class);

                // A shop that types its own SKUs has chosen not to have one
                // made for it, so a blank is a mistake to report, not fill.
                if ($generator->isManual($product->vendor_id)) {
                    throw ValidationException::withMessages([
                        'sku' => 'Enter a SKU for this product - this shop is set to type its own.',
                    ]);
                }

                $product->sku = $generator->generate($product);
                $product->skuWasGenerated = true;
            } elseif (is_string($product->sku)) {
                $product->sku = trim($product->sku);
            }
        });

        // Every product has a base selling unit that mirrors its own price, and
        // its main barcode is findable in product_barcodes. Kept in step here
        // rather than at each place a price or barcode changes — the form, the
        // bulk price page, procurement approval and the importer all save
        // through this model, and none of them has to remember.
        static::saved(function (Product $product) {
            $product->syncBaseUnit();
            $product->syncMainBarcode();
        });

        // A change of cost or selling price, kept for the Price changes tab.
        static::updated(fn (Product $product) => PriceHistoryRecorder::productUpdated($product));
    }

    /**
     * Two creates at the same moment can both be handed the same next SKU; the
     * unique index lets one through. The loser asks the generator for another
     * number and tries again, up to five times, instead of surfacing a raw
     * 1062. A SKU the vendor typed is never retried - that clash is theirs to
     * fix, and the form reports it before it ever gets here.
     */
    protected function performInsert(Builder $query)
    {
        $attempts = 0;

        while (true) {
            try {
                return parent::performInsert($query);
            } catch (UniqueConstraintViolationException $e) {
                if (! $this->skuWasGenerated || ++$attempts >= 5 || ! str_contains($e->getMessage(), 'sku')) {
                    throw $e;
                }

                $this->sku = app(SkuGenerator::class)->for($this->vendor_id, $this->category_id, $this->name, null, $attempts);
            }
        }
    }

    /** Every selling unit, base unit first. */
    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->orderByDesc('is_base')->orderBy('sort_order')->orderBy('id');
    }

    /** The units a vendor adds on top of the base unit — what the form edits. */
    public function extraUnits(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->where('is_base', false)->orderBy('sort_order')->orderBy('id');
    }

    public function defaultUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'default_unit_id');
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }

    /** The aisles this product is recorded as sitting in (Stock Take's map). */
    public function aisles(): BelongsToMany
    {
        return $this->belongsToMany(Aisle::class, 'aisle_products')
            ->using(AisleProduct::class)
            ->withPivot(['id', 'vendor_id', 'source', 'mapped_by', 'mapped_at'])
            ->withTimestamps();
    }

    /**
     * Extra barcodes for the base unit. The main one lives in products.barcode
     * and is mirrored automatically, so it is left out here to keep the form
     * from offering the same code twice.
     */
    public function extraBaseBarcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class)
            ->whereNull('product_unit_id')
            ->where('barcode', '!=', (string) ($this->getRawOriginal('barcode') ?? ''));
    }

    /** Creates or updates the base unit row so it matches this product. */
    public function syncBaseUnit(): void
    {
        $relevant = $this->wasRecentlyCreated
            || $this->wasChanged(['price', 'wholesale_price', 'half_price', 'base_unit'])
            || ! $this->default_unit_id;

        if (! $relevant) {
            return;
        }

        $values = [
            'name' => mb_substr($this->base_unit ?: 'Piece', 0, 64),
            // The stored column, not the accessor: a linked listing's accessor
            // quotes the supplier's live price, and this row mirrors what the
            // vendor actually saved.
            'price' => $this->attributes['price'] ?? 0,
            'wholesale_price' => $this->attributes['wholesale_price'] ?? null,
            'half_price' => $this->attributes['half_price'] ?? null,
        ];

        $unit = ProductUnit::where('product_id', $this->id)->where('is_base', true)->first();

        if ($unit) {
            $unit->update($values);
        } else {
            $unit = ProductUnit::create($values + [
                'product_id' => $this->id,
                'vendor_id' => $this->vendor_id,
                'conversion_factor' => 1,
                'is_base' => true,
                'is_active' => true,
                'sort_order' => 0,
            ]);
        }

        if (! $this->default_unit_id) {
            // Quietly: this is bookkeeping, not an edit anyone made, and a
            // normal save would run this hook again.
            $this->forceFill(['default_unit_id' => $unit->id])->saveQuietly();
        }
    }

    /** Keeps products.barcode findable in product_barcodes as the base unit's code. */
    public function syncMainBarcode(): void
    {
        if (! $this->wasRecentlyCreated && ! $this->wasChanged('barcode')) {
            return;
        }

        $old = $this->wasRecentlyCreated ? null : $this->getOriginal('barcode');

        if (filled($old)) {
            ProductBarcode::where('product_id', $this->id)
                ->whereNull('product_unit_id')
                ->where('barcode', $old)
                ->delete();
        }

        $new = trim((string) $this->barcode);

        if ($new === '') {
            return;
        }

        $existing = ProductBarcode::where('vendor_id', $this->vendor_id)->where('barcode', $new)->first();

        if ($existing && ((int) $existing->product_id !== (int) $this->id || $existing->product_unit_id !== null)) {
            // Another product (or one of this product's own bigger units)
            // already answers to this code. Saving it anyway would leave a scan
            // unable to tell which one the customer is holding.
            throw ValidationException::withMessages([
                'barcode' => "Barcode {$new} is already used by another product or unit in this shop.",
            ]);
        }

        if (! $existing) {
            ProductBarcode::create([
                'vendor_id' => $this->vendor_id,
                'product_id' => $this->id,
                'product_unit_id' => null,
                'barcode' => $new,
            ]);
        }
    }

    public function scopePublished(Builder $query): void
    {
        $query->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('unpublish_at')->orWhere('unpublish_at', '>', now()));
    }

    // "Published" governs whether a product physically exists/is live at all;
    // these two further gate which sales channel(s) it's actually exposed to.
    /**
     * The supplier's product this listing resells, if it is a linked listing.
     *
     * Everything a customer sees about a resold listing resolves from here
     * live — price, stock, photos and description — so a supplier fixing his
     * pictures fixes every listing of them at once. Read it through
     * catalogueSource(), never this relation directly: the relation knows
     * nothing about whether the link is still on, and inside the vendor panel
     * tenancy hides the supplier's row from it.
     */
    public function sourceProduct(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_product_id');
    }

    /** The link that permits this listing to read its source. */
    public function supplierLink(): BelongsTo
    {
        return $this->belongsTo(SupplierLink::class);
    }

    /** Listings other vendors have published from this product. */
    public function resoldListings(): HasMany
    {
        return $this->hasMany(self::class, 'source_product_id');
    }

    /**
     * Whether this listing is resold from a supplier rather than genuinely
     * stocked. Null source means an ordinary product, which is every row that
     * existed before this feature.
     */
    public function isLinked(): bool
    {
        // supplier_link_id counts too. products.source_product_id is
        // ON DELETE SET NULL, so when a supplier deletes his product every
        // listing of it loses its source — but it is still a resold listing
        // (no stock of its own, nothing of its own to show) and must stay
        // hidden, not quietly turn into an ordinary product.
        return $this->source_product_id !== null || $this->supplier_link_id !== null;
    }

    /**
     * Whether this product's units are ours to reserve, dispatch and release.
     *
     * The single answer every stock path asks — checkout, the Paystack
     * confirmation, the observer, the stale-reservation sweep, reseller
     * purchases. A resold listing's goods sit in the supplier's shop and are
     * read, never written, so nothing here may touch a stock row for it.
     */
    public function tracksStock(): bool
    {
        return ! $this->isLinked();
    }

    // Same definition as isLinked(), in SQL.
    public function scopeLinked(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull('products.source_product_id')
            ->orWhereNotNull('products.supplier_link_id'));
    }

    public function scopeOwnStock(Builder $query): Builder
    {
        return $query->whereNull('products.source_product_id')->whereNull('products.supplier_link_id');
    }

    // ── What a customer sees: the catalogue source ──────────────────────────

    /** Memo for catalogueSource() — resolving it can cost a query or two. */
    private bool $catalogueSourceResolved = false;

    private ?self $resolvedCatalogueSource = null;

    /**
     * The product whose photos and description a customer is shown.
     *
     * Itself for an ordinary product. For a resold (linked) listing, the
     * supplier's product — live, the same way price and stock already are —
     * or NULL when that cannot be resolved: link switched off, source
     * unpublished, deleted, or no longer the supplier's. Null means the listing
     * is not shown at all; it never falls back to the listing's own row or to
     * pictures copied onto it in the past.
     *
     * Uses eager-loaded supplierLink / sourceProduct when present (see
     * scopeWithCatalogue) and otherwise reads through SupplierCatalogue, the
     * one gateway allowed across the tenant line.
     */
    public function catalogueSource(): ?self
    {
        if (! $this->isLinked()) {
            return $this;
        }

        if (! $this->catalogueSourceResolved) {
            $this->resolvedCatalogueSource = $this->resolveCatalogueSource();
            $this->catalogueSourceResolved = true;
        }

        return $this->resolvedCatalogueSource;
    }

    private function resolveCatalogueSource(): ?self
    {
        $link = $this->relationLoaded('supplierLink')
            ? $this->supplierLink
            : SupplierLink::find($this->supplier_link_id);

        if (! $link || ! $link->isUsable()) {
            return null;
        }

        // A loaded relation can still read null inside the vendor panel, where
        // tenancy hides the supplier's row — so null falls through to the gateway.
        $source = $this->relationLoaded('sourceProduct') ? $this->sourceProduct : null;
        $source ??= SupplierCatalogue::find($link, (int) $this->source_product_id);

        // The same conditions SupplierCatalogue applies and scopeVisibleOnline
        // repeats in SQL: his, and published.
        if (! $source
            || (int) $source->vendor_id !== (int) $link->supplier_vendor_id
            || $source->status !== 'published') {
            return null;
        }

        return $source;
    }

    /**
     * Eager-load what catalogueSource() needs, so a page of products resolves
     * its supplier photos in three queries rather than several per card.
     */
    public function scopeWithCatalogue(Builder $query): Builder
    {
        return $query->with(['media', 'supplierLink', 'sourceProduct.media']);
    }

    /** The photos a customer is shown, primary first. Empty when there is no source. */
    public function catalogueMedia(): Collection
    {
        return $this->catalogueSource()?->getMedia('product-images') ?? collect();
    }

    /** URL of the primary photo a customer is shown ('' when there is none). */
    public function catalogueImageUrl(string $conversion = ''): string
    {
        return $this->catalogueSource()?->getFirstMediaUrl('product-images', $conversion) ?? '';
    }

    /**
     * The name a customer is shown.
     *
     * The online name when GadgetPlug has set one, otherwise the store's own
     * name — read from the catalogue source, so a resold listing shows its
     * supplier's online name. Staff-facing places (POS, receipts, storekeeper
     * messages, the vendor panel, stock errors) keep using `name`.
     */
    public function displayName(): string
    {
        $source = $this->catalogueSource();

        return (string) (filled($source?->online_name) ? $source->online_name : ($source?->name ?? $this->name));
    }

    /** Words beyond this are ignored: a pasted paragraph is not a search. */
    private const SEARCH_MAX_WORDS = 6;

    /**
     * Storefront search: internal name, online name, brand and category — and,
     * for a resold listing, its supplier's online name, which is what the
     * customer actually sees on it.
     *
     * Word by word: every word typed must appear somewhere in those, in any
     * order, so "redmi 128gb" finds "REDMI 15C 128GB + 4GB" and "anker power
     * bank" finds a power bank by Anker named anything at all.
     *
     * One definition for the catalogue, the search overlay and the feed, so a
     * product findable in one is findable in all three. Each word is escaped:
     * a customer typing "50%" means those characters, not a wildcard.
     */
    public function scopeSearchCatalogue(Builder $query, ?string $term): Builder
    {
        $words = array_slice(preg_split('/\s+/', trim((string) $term), -1, PREG_SPLIT_NO_EMPTY), 0, self::SEARCH_MAX_WORDS);

        foreach ($words as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';

            $query->where(function (Builder $q) use ($like) {
                $q->where('products.name', 'like', $like)
                    ->orWhere('products.online_name', 'like', $like)
                    ->orWhere('products.brand', 'like', $like)
                    ->orWhereExists(function ($src) use ($like) {
                        $src->selectRaw('1')
                            ->from('products as search_src')
                            ->whereColumn('search_src.id', 'products.source_product_id')
                            ->where('search_src.online_name', 'like', $like);
                    })
                    ->orWhereExists(function ($category) use ($like) {
                        $category->selectRaw('1')
                            ->from('categories as search_category')
                            ->whereColumn('search_category.id', 'products.category_id')
                            ->where('search_category.name', 'like', $like);
                    });
            });
        }

        return $query;
    }

    /** The description a customer is shown. */
    public function catalogueDescription(): ?string
    {
        return $this->catalogueSource()?->description;
    }

    /**
     * What a customer may see.
     *
     * A product needs a photo to be shown (887f13f). An ordinary product's own;
     * a resold listing's SUPPLIER's — and only while the link is on and his
     * product is still published and still his, mirroring catalogueSource() in
     * SQL so the catalogue, feed and search agree with the product page.
     */
    public function scopeVisibleOnline(Builder $query): void
    {
        $query->published()->where('show_online', true)
            ->whereHas('vendor', fn (Builder $q) => $q->where('online_sales_enabled', true))
            ->where(function (Builder $q) {
                $q->where(function (Builder $own) {
                    // Both null: an orphaned listing (source deleted) has
                    // only its link id left and must not pass as ordinary.
                    $own->whereNull('products.source_product_id')
                        ->whereNull('products.supplier_link_id')
                        ->whereHas('media', fn (Builder $m) => $m->where('collection_name', 'product-images'));
                })->orWhere(function (Builder $linked) {
                    $linked->whereNotNull('products.source_product_id')
                        ->whereExists(function ($src) {
                            $src->selectRaw('1')
                                ->from('products as catalogue_src')
                                ->whereColumn('catalogue_src.id', 'products.source_product_id')
                                ->where('catalogue_src.status', 'published')
                                ->whereExists(function ($link) {
                                    $link->selectRaw('1')
                                        ->from('supplier_links')
                                        ->whereColumn('supplier_links.id', 'products.supplier_link_id')
                                        ->whereColumn('supplier_links.supplier_vendor_id', 'catalogue_src.vendor_id')
                                        ->where('supplier_links.is_active', true);
                                })
                                ->whereExists(function ($media) {
                                    $media->selectRaw('1')
                                        ->from('media')
                                        ->where('media.model_type', (new self)->getMorphClass())
                                        ->whereColumn('media.model_id', 'catalogue_src.id')
                                        ->where('media.collection_name', 'product-images');
                                });
                        });
                });
            });
    }

    public function scopeVisibleInPos(Builder $query): void
    {
        $query->published()->where('show_in_pos', true);
    }

    /**
     * Units actually available to sell = physical stock minus those held for pending orders.
     *
     * A linked listing holds no stock of its own, so it answers with the
     * supplier's. This is where every PHP reader of stock — the cart, the
     * product page, the checkout guard — resolves it, which is why the
     * interception is here rather than at each of them.
     *
     * Whole units only. This is the online store's figure, and the online
     * store never sells a half: 19½ crates on the shelf is 19 that can be
     * ordered. The till and the shop panel read storeAvailable(), which keeps
     * the half.
     */
    public function getAvailableStockAttribute(): int
    {
        if ($this->isLinked()) {
            return LinkedPricing::stockFor($this);
        }

        return max(0, Quantity::wholeUnits(Quantity::sub($this->stock_quantity, $this->reserved_stock)));
    }

    /**
     * What this sells for.
     *
     * A linked listing quotes the supplier's price plus the link's markup, live,
     * so his price change moves the shelf price with no sync and nothing to run.
     * The stored column is a mirror kept for SQL sorting, and is the fallback
     * when the source is gone or the link switched off — a stale real price
     * beats showing a customer zero.
     */
    public function getPriceAttribute($value)
    {
        // castAttribute, not the raw value: defining an accessor BYPASSES the
        // decimal:2 cast on this column, so returning $value straight would
        // quietly change the type every reader has always seen — which is
        // exactly what it did, and what broke the catalogue export's CSV.
        if (! $this->isLinked() || $this->has_custom_price) {
            return $this->castAttribute('price', $value);
        }

        $resolved = LinkedPricing::priceFor($this);

        return $this->castAttribute('price', $resolved ?? $value);
    }

    /**
     * Products that can actually be bought right now.
     *
     * Own stock is the column; a linked listing's is the supplier's, which SQL
     * has to reach through the source row — the storefront filters and sorts in
     * the database, so an accessor alone would leave every linked listing out of
     * the catalogue.
     */
    public function scopeInStockForSale(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where(function (Builder $own) {
                // At least one WHOLE unit: half a crate cannot be ordered
                // online. For whole stock, >= 1 is exactly the > 0 it was.
                $own->whereNull('source_product_id')
                    ->whereRaw(Quantity::availableSql().' >= 1');
            })->orWhere(function (Builder $linked) {
                $linked->whereNotNull('source_product_id')
                    ->whereExists(function ($sub) {
                        $sub->selectRaw('1')
                            ->from('products as src')
                            ->whereColumn('src.id', 'products.source_product_id')
                            ->whereRaw(Quantity::availableSql('src.').' >= 1');
                    })
                    // The arrangement has to still be on. A switched-off link
                    // stops the listing selling, the same as it stops it pricing.
                    ->whereExists(function ($sub) {
                        $sub->selectRaw('1')
                            ->from('supplier_links')
                            ->whereColumn('supplier_links.id', 'products.supplier_link_id')
                            ->where('supplier_links.is_active', true);
                    });
            });
        });
    }

    // Store-scoped counterparts of the three above, for screens that operate
    // inside one store rather than across the whole vendor.
    //
    // They read store_quantity / store_reserved, which ProductResource's
    // store-scoped query selects onto the model from that store's
    // product_store_stock row. When those are absent — every other caller, the
    // POS feed and storefront included — these fall back to the vendor-wide
    // mirror and behave exactly as available_stock always has. Deliberately
    // separate from available_stock so no existing reader changes meaning.
    //
    // Exact, halves included — unlike available_stock, which is the online
    // store's whole-unit figure. An int for every whole quantity, as before.
    public function storeQuantity(): int|float
    {
        return Quantity::of(array_key_exists('store_quantity', $this->attributes)
            ? $this->attributes['store_quantity']
            : $this->stock_quantity);
    }

    public function storeReserved(): int|float
    {
        return Quantity::of(array_key_exists('store_reserved', $this->attributes)
            ? $this->attributes['store_reserved']
            : $this->reserved_stock);
    }

    public function storeAvailable(): int|float
    {
        return max(0, Quantity::sub($this->storeQuantity(), $this->storeReserved()));
    }

    public function isStoreLowStock(): bool
    {
        $available = $this->storeAvailable();

        return $available > 0 && $available < (int) $this->low_stock_threshold;
    }

    // Single source of truth for the "low stock" boundary — every stock badge
    // across the admin panel and POS reads this instead of a hardcoded number.
    public function getIsLowStockAttribute(): bool
    {
        return $this->available_stock > 0 && $this->available_stock < $this->low_stock_threshold;
    }

    // Profit/margin/markup are always derived from price + cost_price, never stored —
    // null whenever cost_price hasn't been set, rather than faking a number.
    public function getProfitAttribute(): ?float
    {
        if ($this->cost_price === null) {
            return null;
        }

        return (float) $this->price - (float) $this->cost_price;
    }

    public function getMarginPercentAttribute(): ?float
    {
        if ($this->cost_price === null || (float) $this->price <= 0) {
            return null;
        }

        return ($this->profit / (float) $this->price) * 100;
    }

    public function getMarkupPercentAttribute(): ?float
    {
        if ($this->cost_price === null || (float) $this->cost_price <= 0) {
            return null;
        }

        return ($this->profit / (float) $this->cost_price) * 100;
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    /** The shop's own category: what every shop screen, report and the till show. */
    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    /** Where the website lists it, and what affiliate rates and reseller discounts read. */
    public function marketCategory()
    {
        return $this->belongsTo(Category::class, 'market_category_id');
    }

    // Who this is bought from. Set on import from the vendor's own file, and
    // nulled rather than cascaded if the supplier record is ever removed.
    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    // The one branch this product belongs to. A product lives in exactly one
    // store: it never appears in another store's catalogue, inventory or till.
    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    // Per-store stock rows. With a home store this is a single row, held at
    // that store — the quantity, where store() is the identity.
    public function storeStocks()
    {
        return $this->hasMany(ProductStoreStock::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('product-images')
            ->useDisk('public')          // which disk to store on
            ->withResponsiveImages();    // auto-generates srcset sizes (optional but nice)
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->fit(Fit::Crop, 300, 300)
            ->quality(90)
            ->sharpen(10)
            ->nonQueued();

        $this->addMediaConversion('preview')
            ->fit(Fit::Crop, 800, 800)
            ->quality(90)
            ->sharpen(5)
            ->nonQueued();

        // What the social feed serves.
        //
        // The feed is an endless scroll of images on Nigerian mobile data, so
        // the existing 'preview' — 800px square at quality 90, JPEG or PNG — is
        // several times heavier than it can afford. WebP at quality 72 carries
        // the same picture at a fraction of the bytes, and 'contain' rather than
        // 'crop' because a post shows the whole product, not a square of it.
        //
        // Queued, unlike the two above: this is a third conversion on every
        // upload and doing it in-request would slow the vendor's product form
        // for the sake of a screen they are not looking at. Product::feedImage()
        // falls back to 'preview' until it exists, so an upload is never
        // waiting on it and a stalled queue degrades to heavier images rather
        // than broken ones.
        $this->addMediaConversion('feed')
            ->format('webp')
            ->fit(Fit::Contain, 800, 800)
            ->quality(72)
            ->queued();

        // The second entry in the feed's srcset — served to narrow phones,
        // which is most of them.
        $this->addMediaConversion('feed_small')
            ->format('webp')
            ->fit(Fit::Contain, 400, 400)
            ->quality(70)
            ->queued();

        // The picture on a Stock Take product card: 96px WebP, a few KB, so a
        // phone can hold thousands for counting with no network. Queued like
        // the feed's; the task pack falls back to 'thumb' until it exists.
        $this->addMediaConversion('count_thumb')
            ->format('webp')
            ->fit(Fit::Crop, 96, 96)
            ->quality(70)
            ->queued();
    }

    /**
     * The image a feed post shows, with everything that can go wrong handled.
     *
     * Falls back through the conversions in weight order and ends at a static
     * placeholder, because a feed of broken image icons is worse than a feed of
     * heavy ones — and a product whose upload failed should still be sellable.
     *
     * A resold listing shows its supplier's photo (catalogueSource()).
     *
     * @return array{src: string, srcset: ?string, ready: bool}
     */
    public function feedImage(): array
    {
        $media = $this->catalogueSource()?->getFirstMedia('product-images');

        if (! $media) {
            return ['src' => asset('images/product-placeholder.svg'), 'srcset' => null, 'ready' => false];
        }

        $feed = $media->hasGeneratedConversion('feed') ? $media->getUrl('feed') : null;
        $small = $media->hasGeneratedConversion('feed_small') ? $media->getUrl('feed_small') : null;

        // Not generated yet — a queue that has not caught up, or one that is not
        // running at all. Serving the heavier preview is the honest degradation.
        if (! $feed) {
            return [
                'src' => $media->hasGeneratedConversion('preview')
                    ? $media->getUrl('preview')
                    : $media->getUrl(),
                'srcset' => null,
                'ready' => false,
            ];
        }

        return [
            'src' => $feed,
            'srcset' => $small ? "{$small} 400w, {$feed} 800w" : null,
            'ready' => true,
        ];
    }
}

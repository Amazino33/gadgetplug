<?php

namespace App\Services\Products;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * All Products' data (admin panel): every vendor's products at once, so the
 * page can search, filter, sort and page in the browser with no trip to the
 * server. The admin counterpart of ProductCatalogue.
 *
 * Rows are compact arrays (see COLUMNS). Built once per version and cached
 * as the JSON the page receives; version() is a few cheap aggregates the page
 * asks for every minute.
 *
 * Built from plain rows, not models: for 20,000 products and their photos,
 * hydrating Media models and asking each for its URL took over ten seconds.
 *
 * Never cost. The catalogue editor reads this too, so it names its columns
 * and carries no cost price or anything worked out from it. The commission
 * and discount overrides are in it only for a super-admin.
 */
class AdminProductCatalogue
{
    /** What each position in a row holds; the page reads rows by this list. */
    public const COLUMNS = [
        'id', 'name', 'online_name', 'vendor', 'category', 'brand', 'sku', 'barcode', 'status', 'price',
        'photo', 'photos', 'online', 'show_online', 'source', 'supplier', 'resellers',
        'created', 'commission', 'discount',
    ];

    private const COLLECTION = 'product-images';

    /** A token that changes whenever anything shown on the list changes. */
    public function version(): string
    {
        $media = DB::table('media')
            ->where('model_type', (new Product)->getMorphClass())
            ->where('collection_name', self::COLLECTION);

        $parts = [
            DB::table('products')->count(),
            DB::table('products')->max('id'),
            DB::table('products')->max('updated_at'),
            (clone $media)->count(),
            (clone $media)->max('id'),
            (clone $media)->max('updated_at'),
            // Vendor names, and whether a shop sells online (what "Online" depends on).
            DB::table('vendors')->count(),
            DB::table('vendors')->max('updated_at'),
            DB::table('categories')->max('updated_at'),
            DB::table('supplier_links')->max('updated_at'),
        ];

        return substr(sha1(json_encode($parts)), 0, 16);
    }

    /** The whole catalogue as the page receives it, cached per version. */
    public function json(bool $withOverrides): string
    {
        $version = $this->version();
        $key = 'admin-product-catalogue:' . ($withOverrides ? 'full' : 'editor') . ":{$version}";

        return Cache::remember($key, now()->addHours(6), fn () => json_encode(
            $this->fresh($withOverrides) + ['v' => $version],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * @return array{v: string, columns: array<int, string>, vendors: array<int, string>, categories: array<int, string>, rows: array<int, array<int, mixed>>, built_at: string}
     */
    public function build(bool $withOverrides): array
    {
        return json_decode($this->json($withOverrides), true);
    }

    /**
     * The same rows for a few products: the first page, sent with the page so
     * it shows before the full list arrives.
     *
     * @return array<int, array<int, mixed>>
     */
    public function rowsFor(Collection $ids, bool $withOverrides): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        $products = $this->products($withOverrides)->whereIn('products.id', $ids)->get();
        $order = $ids->flip();

        // Only these products' photos and resellers, not the whole platform's.
        return $this->rows($products->sortBy(fn ($p) => $order[$p->id])->values(), $withOverrides, $ids->all());
    }

    /** The first page as the list opens it: vendor A–Z, then name. */
    public function firstIds(int $limit): Collection
    {
        return DB::table('products')
            ->leftJoin('vendors', 'vendors.id', '=', 'products.vendor_id')
            ->orderBy('vendors.name')
            ->orderBy('products.name')
            ->limit($limit)
            ->pluck('products.id');
    }

    private function fresh(bool $withOverrides): array
    {
        $products = $this->products($withOverrides)->get();

        return [
            'columns'    => self::COLUMNS,
            'vendors'    => DB::table('vendors')->orderBy('name')->pluck('name', 'id')->all(),
            'categories' => DB::table('categories')
                ->whereIn('id', $products->pluck('category_id')->filter()->unique()->values())
                ->orderBy('name')
                ->pluck('name', 'id')
                ->all(),
            'rows'       => $this->rows($products, $withOverrides),
            'built_at'   => now()->toIso8601ZuluString(),
        ];
    }

    private function products(bool $withOverrides)
    {
        $columns = [
            'products.id', 'products.vendor_id', 'products.name', 'products.online_name', 'products.sku',
            'products.barcode', 'products.brand', 'products.category_id', 'products.status', 'products.show_online',
            'products.unpublish_at', 'products.price', 'products.source_product_id', 'products.supplier_link_id',
            'products.created_at',
        ];

        if ($withOverrides) {
            array_push($columns, 'products.commission_rate', 'products.reseller_discount');
        }

        return DB::table('products')->select($columns)->orderBy('products.id');
    }

    /** @param  array<int, int>|null  $only  just these products (the first page), or all */
    private function rows(Collection $products, bool $withOverrides, ?array $only = null): array
    {
        $sources = $products->whereNotNull('source_product_id')->pluck('source_product_id')->all();
        [$photo, $photoCount] = $this->photos($only === null ? null : array_merge($only, $sources));
        $online = DB::table('vendors')->where('online_sales_enabled', true)->pluck('id')->flip()->all();
        $suppliers = $this->supplierNames();
        $resellers = DB::table('products')->whereNotNull('source_product_id')
            ->when($only !== null, fn ($q) => $q->whereIn('source_product_id', $only))
            ->groupBy('source_product_id')->selectRaw('source_product_id, count(*) as n')
            ->pluck('n', 'source_product_id')->all();
        $now = time();

        $rows = [];

        foreach ($products as $p) {
            // A resold listing shows its supplier's photos, as customers see them.
            $catalogueId = $p->source_product_id ?? $p->id;
            $status = ($p->status === 'published' && $p->unpublish_at && strtotime($p->unpublish_at) < $now) ? 'expired' : $p->status;

            $rows[] = [
                $p->id,
                $p->name,
                $p->online_name ?: null,
                $p->vendor_id,
                $p->category_id,
                $p->brand ?: null,
                $p->sku ?: null,
                $p->barcode ?: null,
                $status,
                (float) $p->price,
                $photo[$catalogueId] ?? null,
                $photoCount[$catalogueId] ?? 0,
                // The same test as Product::scopeVisibleOnline(): published,
                // shown online, its shop sells online, and a photo of its own.
                $p->status === 'published' && $p->show_online && isset($online[$p->vendor_id]) && ($photoCount[$p->id] ?? 0) > 0,
                (bool) $p->show_online,
                $p->source_product_id,
                $p->source_product_id ? ($suppliers[$p->supplier_link_id] ?? 'a supplier') : null,
                (int) ($resellers[$p->id] ?? 0),
                $p->created_at ? strtotime($p->created_at) : null,
                $withOverrides && $p->commission_rate !== null ? (float) $p->commission_rate : null,
                $withOverrides && $p->reseller_discount !== null ? (float) $p->reseller_discount : null,
            ];
        }

        return $rows;
    }

    /**
     * Each product's main photo (its thumbnail where one was made) and how
     * many photos it has.
     *
     * @return array{0: array<int, string>, 1: array<int, int>}
     */
    private function photos(?array $only = null): array
    {
        $first = [];
        $count = [];

        DB::table('media')
            ->where('model_type', (new Product)->getMorphClass())
            ->where('collection_name', self::COLLECTION)
            ->when($only !== null, fn ($q) => $q->whereIn('model_id', $only))
            ->select(['id', 'model_id', 'file_name', 'disk', 'conversions_disk', 'order_column', 'generated_conversions'])
            ->lazyById(5000)
            ->each(function ($media) use (&$first, &$count) {
                $id = $media->model_id;
                $count[$id] = ($count[$id] ?? 0) + 1;
                // The main photo is the lowest order_column.
                if (! isset($first[$id]) || (int) $media->order_column < (int) $first[$id]->order_column) {
                    $first[$id] = $media;
                }
            });

        $url = $this->urlMaker($first);
        $urls = [];
        foreach ($first as $id => $media) {
            $urls[$id] = $url($media);
        }

        return [$urls, $count];
    }

    /**
     * How to turn a media row into its URL without a model per photo.
     *
     * Media Library's default layout is "{id}/{file}" and, for the thumbnail,
     * "{id}/conversions/{name}-thumb.jpg", under the disk's URL. That is
     * checked against Media Library itself on a few photos first; if it ever
     * disagrees (another path generator, another format), every URL comes
     * from Media Library instead, slower but right.
     */
    private function urlMaker(array $sample): \Closure
    {
        $prefix = [];
        $guess = function ($m) use (&$prefix): string {
            $thumb = (json_decode($m->generated_conversions ?? '[]', true)['thumb'] ?? false) === true;
            $disk = $thumb ? ($m->conversions_disk ?: $m->disk) : $m->disk;
            $prefix[$disk] ??= rtrim(Storage::disk($disk)->url(''), '/') . '/';

            return $prefix[$disk] . $m->id . '/' . ($thumb
                ? 'conversions/' . pathinfo($m->file_name, PATHINFO_FILENAME) . '-thumb.jpg'
                : $m->file_name);
        };
        $real = function ($m): string {
            $media = Media::find($m->id);

            return $media?->hasGeneratedConversion('thumb') ? $media->getUrl('thumb') : (string) $media?->getUrl();
        };

        // A few with a thumbnail and a few without: the two paths differ.
        $withThumb = $withoutThumb = [];
        foreach ($sample as $m) {
            $hasThumb = str_contains((string) $m->generated_conversions, '"thumb":true');
            if ($hasThumb && count($withThumb) < 3) {
                $withThumb[] = $m;
            } elseif (! $hasThumb && count($withoutThumb) < 3) {
                $withoutThumb[] = $m;
            }
            if (count($withThumb) + count($withoutThumb) === 6) {
                break;
            }
        }

        foreach ([...$withThumb, ...$withoutThumb] as $m) {
            if ($guess($m) !== $real($m)) {
                return $real;
            }
        }

        return $guess;
    }

    /** @return array<int, string> supplier link id => the supplier's name */
    private function supplierNames(): array
    {
        return DB::table('supplier_links')
            ->leftJoin('vendors', 'vendors.id', '=', 'supplier_links.supplier_vendor_id')
            ->pluck('vendors.name', 'supplier_links.id')
            ->map(fn ($name) => $name ?: 'Unknown supplier')
            ->all();
    }
}

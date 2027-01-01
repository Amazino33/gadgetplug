<?php

declare(strict_types=1);

namespace App\Services\Categories;

use App\Models\Category;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gives every shop its own copy of each category its products use, and moves
 * that shop's products onto the copies.
 *
 * Before this, categories were one list shared by every shop. The shared rows
 * stay where they are as market categories (vendor_id NULL), the list the website,
 * affiliate rates and reseller discounts read through products.market_category_id.
 * A shop only ever sees its own copies, so a category none of its products use
 * is simply never copied into it.
 *
 * Safe to run again: a product already on its own shop's category is left
 * alone, and a category that already has a copy in the shop reuses it.
 * Archived products move too, so their history keeps a category the shop owns.
 */
class ShopCategorySplitter
{
    public function __construct(private ShopCategories $categories) {}

    /**
     * @return array{categories: int, products: int}
     */
    public function splitVendor(int $vendorId): array
    {
        $usedIds = DB::table('products')
            ->where('vendor_id', $vendorId)
            ->whereNotNull('category_id')
            ->distinct()
            ->pluck('category_id');

        // Categories this shop's products use that the shop does not own yet.
        $foreign = Category::query()
            ->whereIn('id', $usedIds)
            ->where(fn ($q) => $q->whereNull('vendor_id')->orWhere('vendor_id', '!=', $vendorId))
            ->get();

        if ($foreign->isEmpty()) {
            return ['categories' => 0, 'products' => 0];
        }

        // A sub-category needs its parent copied first, even when no product
        // sits in the parent itself.
        $parents = Category::query()
            ->whereIn('id', $foreign->pluck('parent_id')->filter()->unique())
            ->get();

        $made = 0;
        $moved = 0;
        $map = [];

        foreach ($parents->merge($foreign)->unique('id')->sortBy(fn (Category $c) => $c->parent_id === null ? 0 : 1) as $source) {
            $parentId = $source->parent_id !== null ? ($map[$source->parent_id] ?? null) : null;
            [$copyId, $isNew] = $this->categories->copyOf($source, $vendorId, $parentId);
            $map[$source->id] = $copyId;
            $made += $isNew ? 1 : 0;
        }

        foreach ($foreign as $source) {
            $marketId = $this->marketIdOf($source);

            $moved += DB::table('products')
                ->where('vendor_id', $vendorId)
                ->where('category_id', $source->id)
                ->update([
                    'category_id' => $map[$source->id],
                    // The website category was filled from category_id by the
                    // migration; fill it here too for anything made since.
                    'market_category_id' => DB::raw('COALESCE(market_category_id, '.($marketId === null ? 'NULL' : (int) $marketId).')'),
                    // Tills and the Products list fetch "what changed since";
                    // a new category id is a change they must pick up.
                    'updated_at' => now(),
                ]);
        }

        return ['categories' => $made, 'products' => $moved];
    }

    /**
     * Undo: move each shop's products back onto the market category their copy
     * came from, and remove copies left empty. Categories a shop made itself
     * have nowhere to go back to and stay as they are.
     *
     * @return array{products: int, removed: int, kept: int}
     */
    public function undoVendor(int $vendorId): array
    {
        $copies = Category::forShop($vendorId)->whereNotNull('market_category_id')->get();
        $moved = 0;

        foreach ($copies as $copy) {
            $moved += DB::table('products')
                ->where('vendor_id', $vendorId)
                ->where('category_id', $copy->id)
                ->update(['category_id' => $copy->market_category_id, 'updated_at' => now()]);
        }

        $removed = 0;

        // Children before parents, and only the ones nothing points at.
        foreach ($copies->sortByDesc(fn (Category $c) => $c->parent_id === null ? 0 : 1) as $copy) {
            $inUse = DB::table('products')->where('category_id', $copy->id)->exists()
                || Category::where('parent_id', $copy->id)->exists();

            if (! $inUse) {
                $copy->delete();
                $removed++;
            }
        }

        return [
            'products' => $moved,
            'removed' => $removed,
            'kept' => Category::forShop($vendorId)->count(),
        ];
    }

    /** Products whose category belongs to no shop or to a different shop. */
    public function strayProducts(?int $vendorId = null): Collection
    {
        return DB::table('products')
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->when($vendorId, fn ($q) => $q->where('products.vendor_id', $vendorId))
            ->where(fn ($q) => $q->whereNull('categories.vendor_id')->orWhereColumn('categories.vendor_id', '!=', 'products.vendor_id'))
            ->groupBy('products.vendor_id')
            ->selectRaw('products.vendor_id as vendor_id, COUNT(*) as n')
            ->pluck('n', 'vendor_id');
    }

    /** The market category a source stands for: itself, or the one it was copied from. */
    private function marketIdOf(Category $source): ?int
    {
        return $source->vendor_id === null ? $source->id : $source->market_category_id;
    }
}

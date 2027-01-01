<?php

declare(strict_types=1);

namespace App\Services\Categories;

use App\Models\Category;
use Illuminate\Support\Facades\DB;

/**
 * A shop's own categories: finding, making and copying them.
 *
 * Every product sits in a category its own shop owns. Anything that would put a
 * product somewhere else (an older code path handing over a market category, a
 * linked listing copied from another shop) goes through intoShop(), which swaps
 * in the shop's copy, so the rule holds on every path without each one knowing.
 */
class ShopCategories
{
    /**
     * The shop's own category standing for $categoryId: the category itself when
     * the shop already owns it, otherwise the shop's copy (made if needed).
     */
    public function intoShop(int $categoryId, int $vendorId): int
    {
        $source = Category::query()->whereKey($categoryId)->first();

        if ($source === null || (int) $source->vendor_id === $vendorId) {
            return $categoryId;
        }

        $parentId = $source->parent_id !== null ? $this->intoShop((int) $source->parent_id, $vendorId) : null;

        return $this->copyOf($source, $vendorId, $parentId)[0];
    }

    /**
     * The shop's copy of $source, made by an earlier call or made now.
     *
     * @return array{0: int, 1: bool} copy id, and whether it was just made
     */
    public function copyOf(Category $source, int $vendorId, ?int $parentId): array
    {
        $marketId = $source->vendor_id === null ? $source->id : $source->market_category_id;

        $existing = Category::forShop($vendorId)
            ->when($marketId !== null,
                fn ($q) => $q->where('market_category_id', $marketId),
                fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($source->name)])->where('parent_id', $parentId))
            ->value('id');

        if ($existing !== null) {
            return [(int) $existing, false];
        }

        $copy = Category::create([
            'vendor_id' => $vendorId,
            'market_category_id' => $marketId,
            'parent_id' => $parentId,
            'name' => $source->name,
            'description' => $source->description,
            'is_active' => $source->is_active ?? true,
            'sort' => $source->sort ?? 0,
            // Website presentation stays on the market category.
            'show_on_home' => false,
        ]);

        return [$copy->id, true];
    }

    /**
     * The shop's category called $name (any case), made if it has none. A new one
     * is linked to the market category of the same name when there is one, so its
     * products still land somewhere sensible on the website.
     */
    public function named(string $name, int $vendorId): int
    {
        $name = trim($name) ?: 'Uncategorised';

        $existing = Category::forShop($vendorId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->orderBy('id')->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        $marketId = Category::market()->whereNull('parent_id')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');

        return Category::create([
            'vendor_id' => $vendorId,
            'market_category_id' => $marketId,
            'name' => $name,
            'is_active' => true,
            'show_on_home' => false,
        ])->id;
    }

    public function uncategorised(int $vendorId): int
    {
        return $this->named('Uncategorised', $vendorId);
    }

    /** True when $categoryId is one of this shop's own categories. */
    public function owns(int $vendorId, mixed $categoryId): bool
    {
        return filled($categoryId) && DB::table('categories')->where('id', (int) $categoryId)->where('vendor_id', $vendorId)->exists();
    }

    /**
     * The shop's categories for a picker: top-level ones in order, each followed
     * by its sub-categories shown as "Food › Rice".
     *
     * @return array<int, string>
     */
    public function options(int $vendorId): array
    {
        $all = Category::forShop($vendorId)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'parent_id']);
        $out = [];

        foreach ($all->whereNull('parent_id') as $top) {
            $out[$top->id] = $top->name;

            foreach ($all->where('parent_id', $top->id) as $child) {
                $out[$child->id] = $top->name.' › '.$child->name;
            }
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Models\Category;
use App\Services\Reporting\SalesProfit\SalesProfitFilters;
use App\Services\Reporting\SalesProfit\SalesProfitReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reports → By category: what each of the shop's categories sold, earned and
 * holds right now.
 *
 * The money reads the very same sold lines as Sales & Profit
 * (SalesProfitReport::lines()), so for the same period and branch the totals
 * here equal that report's tiles. A line counts under the category its product
 * is in today. Refunds are left out here, as on Sales & Profit's product rows.
 *
 * Quantities are in base units (pieces, bottles): a crate of 12 counts as 12,
 * so a category's units add up whatever mix of packs it sold in.
 *
 * Stock is what the products hold now (products.stock_quantity, one branch per
 * product), valued at their current cost price.
 *
 * Sub-categories roll up into their parent: the parent's row is the total, and
 * its children (plus anything filed straight under the parent) sit beneath it.
 */
final class CategoryReport
{
    public const NONE = 0;

    private readonly SalesProfitReport $sales;

    public function __construct(private readonly SalesProfitFilters $filters)
    {
        $this->sales = new SalesProfitReport($filters);
    }

    /**
     * Top-level rows, each with its sub-category rows in `children`, biggest
     * sales first; plus the shop-wide `totals`.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function build(): array
    {
        $sold = $this->soldByCategory();
        $stock = $this->stockByCategory();

        // 0 (NONE) stays in: products with no category are their own row.
        $ids = collect(array_keys($sold))->merge(array_keys($stock))->unique()->values();

        // The shop's own categories, plus any a product still points at outside
        // the shop (before categories:split-per-shop has run), so nothing sold
        // ever drops out of the totals.
        $categories = Category::query()
            ->where(fn ($q) => $q->where('vendor_id', $this->filters->vendorId)->orWhereIn('id', $ids))
            ->get(['id', 'name', 'parent_id', 'sort'])
            ->keyBy('id');

        $leaf = function (int $id, string $name) use ($sold, $stock): array {
            return [
                'id' => $id,
                'name' => $name,
                ...self::blank(),
                ...($sold[$id] ?? []),
                ...($stock[$id] ?? []),
            ];
        };

        $tops = [];

        foreach ($ids as $id) {
            $category = $categories->get($id);
            $parentId = $category?->parent_id !== null && $categories->has($category->parent_id) ? (int) $category->parent_id : null;
            $topId = $parentId ?? (int) $id;
            $topName = $categories->get($topId)?->name ?? 'No category';

            $tops[$topId] ??= ['id' => $topId, 'name' => $topName, 'sort' => (int) ($categories->get($topId)?->sort ?? 0), 'children' => []];

            $tops[$topId]['children'][] = $parentId === null
                // Filed straight under a top-level category that has sub-categories.
                ? [...$leaf((int) $id, $topName), 'direct' => true]
                : [...$leaf((int) $id, $category->name), 'direct' => false];
        }

        $totals = self::blank();
        $rows = [];

        foreach ($tops as $top) {
            $children = collect($top['children'])->sortByDesc('sales')->values();
            $row = ['id' => $top['id'], 'name' => $top['name'], ...self::sum($children)];

            // A category with no sub-categories has nothing to open.
            $row['children'] = $children->count() === 1 && $children[0]['direct'] ? [] : $children->all();

            $rows[] = $row;
            $totals = self::sum(collect([$totals, $row]));
        }

        $totals = self::finish($totals, $totals['sales']);
        $rows = collect($rows)
            ->map(function (array $row) use ($totals) {
                $row = self::finish($row, $totals['sales']);
                $row['children'] = array_map(fn ($c) => self::finish($c, $totals['sales']), $row['children']);

                return $row;
            })
            ->sortBy([['sales', 'desc'], ['name', 'asc']])
            ->values()
            ->all();

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Every product in a category (a top-level one includes its
     * sub-categories, unless $only): what it sold and holds, biggest sales first.
     *
     * @return list<array<string, mixed>>
     */
    public function products(int $categoryId, bool $only = false): array
    {
        $ids = match (true) {
            $categoryId === self::NONE => [self::NONE],
            $only => [$categoryId],
            default => Category::query()->where('parent_id', $categoryId)->pluck('id')->push($categoryId)->all(),
        };

        $sold = $this->sales->lines()
            ->where(fn ($q) => in_array(self::NONE, $ids, true) ? $q->whereNull('l.category_id') : $q->whereIn('l.category_id', $ids))
            ->groupBy('l.product_id')
            ->selectRaw('l.product_id, MIN(l.product_name) as name')
            ->selectRaw(self::moneySql())
            ->get()
            ->keyBy('product_id');

        $stock = $this->stockQuery()
            ->where(fn ($q) => in_array(self::NONE, $ids, true) ? $q->whereNull('category_id') : $q->whereIn('category_id', $ids))
            ->groupBy('id', 'name')
            ->selectRaw('id as product_id, name')
            ->selectRaw(self::stockSql())
            ->get()
            ->keyBy('product_id');

        return $sold->keys()->merge($stock->keys())->unique()
            ->map(fn ($id) => self::finish([
                'id' => (int) $id,
                'name' => $stock[$id]->name ?? $sold[$id]->name,
                ...self::blank(),
                ...self::fromRow($sold[$id] ?? null),
                ...self::stockFromRow($stock[$id] ?? null),
            ], null))
            ->sortBy([['sales', 'desc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    // ── Reading ──────────────────────────────────────────────────────

    /** @return array<int, array<string, float|int>> category id (0 = none) → money */
    private function soldByCategory(): array
    {
        return $this->sales->lines()
            ->groupBy('l.category_id')
            ->selectRaw('l.category_id')
            ->selectRaw(self::moneySql())
            ->get()
            ->mapWithKeys(fn ($r) => [(int) ($r->category_id ?? self::NONE) => self::fromRow($r)])
            ->all();
    }

    /** @return array<int, array<string, float|int>> category id (0 = none) → stock */
    private function stockByCategory(): array
    {
        return $this->stockQuery()
            ->groupBy('category_id')
            ->selectRaw('category_id')
            ->selectRaw(self::stockSql())
            ->get()
            ->mapWithKeys(fn ($r) => [(int) ($r->category_id ?? self::NONE) => self::stockFromRow($r)])
            ->all();
    }

    /** The products whose stock counts: this shop, the branches in view, not archived. */
    private function stockQuery()
    {
        $f = $this->filters;

        return DB::table('products')
            ->where('vendor_id', $f->vendorId)
            ->where('status', '!=', 'archived')
            ->when($f->storeIds !== null, fn ($q) => $q->whereIn('store_id', $f->storeIds ?: [0]))
            ->when($f->storeId !== null, fn ($q) => $q->where('store_id', $f->storeId));
    }

    private static function moneySql(): string
    {
        return 'SUM(l.base_qty) as qty,
                COALESCE(SUM(l.net_total), 0) as sales,
                SUM(l.line_cost) as cost,
                SUM(l.line_profit) as profit,
                COALESCE(SUM(CASE WHEN l.line_cost IS NOT NULL THEN l.net_total END), 0) as costed_sales,
                COALESCE(SUM(CASE WHEN l.line_cost IS NULL THEN l.net_total END), 0) as no_cost_sales';
    }

    private static function stockSql(): string
    {
        return 'COUNT(*) as products,
                COALESCE(SUM(CASE WHEN stock_quantity > 0 THEN stock_quantity END), 0) as on_hand,
                COALESCE(SUM(CASE WHEN stock_quantity > 0 AND cost_price > 0 THEN stock_quantity * cost_price END), 0) as stock_value';
    }

    // ── Shaping ──────────────────────────────────────────────────────

    /** @return array<string, float|int> */
    private static function blank(): array
    {
        return [
            'qty' => 0.0, 'sales' => 0.0, 'cost' => 0.0, 'profit' => 0.0,
            'costed_sales' => 0.0, 'no_cost_sales' => 0.0,
            'products' => 0, 'on_hand' => 0.0, 'stock_value' => 0.0,
        ];
    }

    private static function fromRow(?object $r): array
    {
        return $r === null ? [] : [
            'qty' => (float) $r->qty,
            'sales' => (float) $r->sales,
            'cost' => (float) ($r->cost ?? 0),
            'profit' => (float) ($r->profit ?? 0),
            'costed_sales' => (float) $r->costed_sales,
            'no_cost_sales' => (float) $r->no_cost_sales,
        ];
    }

    private static function stockFromRow(?object $r): array
    {
        return $r === null ? [] : [
            'products' => (int) $r->products,
            'on_hand' => (float) $r->on_hand,
            'stock_value' => (float) $r->stock_value,
        ];
    }

    /** Adds up the additive figures of several rows. */
    private static function sum(Collection $rows): array
    {
        return collect(self::blank())->map(fn ($zero, $key) => $rows->sum($key) + $zero)->all();
    }

    /** Margin and share of sales, worked out last so they are never summed. */
    private static function finish(array $row, ?float $totalSales): array
    {
        foreach (['qty', 'sales', 'cost', 'profit', 'costed_sales', 'no_cost_sales', 'stock_value'] as $key) {
            $row[$key] = round((float) $row[$key], 2);
        }

        $row['margin'] = $row['costed_sales'] > 0 ? round($row['profit'] / $row['costed_sales'] * 100, 1) : null;
        $row['share'] = $totalSales !== null && $totalSales > 0 ? round($row['sales'] / $totalSales * 100, 1) : null;

        return $row;
    }
}

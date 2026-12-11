<?php

declare(strict_types=1);

namespace App\Services\Reporting\SalesProfit;

use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\Procurement;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\User;
use App\Services\Products\PriceBelowCost;
use App\Services\Reporting\PosReturnCosts;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reports → Sales & Profit: every product sold in a period, what it earned,
 * and which ones lost money.
 *
 * Everything reads one set of sold lines — shop sales (pos_sale_items, with
 * the net_total / line_cost / line_profit SaleLineCosting saved) and online
 * order lines (order_items, costed the same way) — so the tiles, the product
 * rows, the receipts and the export always agree. No top-N: every product.
 *
 * Profit is on the lines that have a cost. A line without one is "No cost",
 * never 0% or 100% profit.
 */
final class SalesProfitReport
{
    public const STATUSES = ['loss', 'low', 'no_cost', 'ok'];

    public const PRODUCT_SORTS = ['product', 'unit', 'qty', 'avg_price', 'avg_cost', 'sales', 'cost', 'profit', 'margin'];

    public const SALE_SORTS = ['sold_at', 'receipt', 'items', 'total', 'cost', 'profit'];

    public function __construct(private readonly SalesProfitFilters $filters) {}

    // ── The sold lines ───────────────────────────────────────────────

    /** Every sold line in the period, with every filter applied, as `l`. */
    public function lines(): Builder
    {
        $f = $this->filters;

        $pos = DB::table('pos_sale_items as i')
            ->join('pos_sales as s', 's.id', '=', 'i.pos_sale_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('s.vendor_id', $f->vendorId)
            ->where('s.status', '!=', 'voided')
            ->whereBetween(DB::raw('COALESCE(s.completed_at, s.created_at)'), [$f->from, $f->to])
            ->when($f->storeIds !== null, fn ($q) => $q->whereIn('s.store_id', $f->storeIds ?: [0]))
            ->selectRaw("'pos' as channel")
            ->selectRaw('s.id as sale_id, s.reference as receipt')
            ->selectRaw('COALESCE(s.completed_at, s.created_at) as sold_at')
            ->selectRaw('s.cashier_id, s.store_id, s.payment_method')
            ->selectRaw('i.id as line_id, i.product_id, i.product_name, p.category_id')
            ->selectRaw("COALESCE(i.unit_name, p.base_unit, 'Piece') as unit_name")
            ->selectRaw('COALESCE(i.unit_qty, i.quantity) as qty_sold, i.quantity as base_qty')
            ->selectRaw('COALESCE(i.discount_amount, 0) as discount')
            ->selectRaw('COALESCE(i.net_total, i.total) as net_total')
            ->selectRaw('i.line_cost, i.line_profit, i.cost_source');

        $lines = $pos;

        if ($f->includeOnline && $f->storeIds === null) {
            $costSql = 'CASE WHEN oi.cost_total > 0 THEN oi.cost_total WHEN oi.unit_cost > 0 THEN oi.quantity * oi.unit_cost END';

            $online = DB::table('order_items as oi')
                ->join('orders as o', 'o.id', '=', 'oi.order_id')
                ->join('products as p', 'p.id', '=', 'oi.product_id')
                ->where('oi.vendor_id', $f->vendorId)
                ->whereIn('o.status', ['paid', 'delivered'])
                ->whereBetween('o.created_at', [$f->from, $f->to])
                ->selectRaw("'online' as channel")
                ->selectRaw('o.id as sale_id, o.reference as receipt')
                ->selectRaw('o.created_at as sold_at')
                ->selectRaw('NULL as cashier_id, NULL as store_id, o.payment_method')
                ->selectRaw('oi.id as line_id, oi.product_id, COALESCE(oi.product_name, p.name) as product_name, p.category_id')
                // GadgetPlug's online orders are sold in the product's base unit
                // (order_items has no unit columns here, unlike bizac's market).
                ->selectRaw("COALESCE(p.base_unit, 'Piece') as unit_name")
                ->selectRaw('oi.quantity as qty_sold, oi.quantity as base_qty')
                ->selectRaw('0 as discount')
                ->selectRaw('oi.quantity * oi.unit_price as net_total')
                ->selectRaw("$costSql as line_cost")
                ->selectRaw("oi.quantity * oi.unit_price - ($costSql) as line_profit")
                ->selectRaw("CASE WHEN oi.cost_total > 0 THEN 'batch' WHEN oi.unit_cost > 0 THEN 'fallback' END as cost_source");

            $lines = $pos->unionAll($online);
        }

        $q = DB::query()->fromSub($lines, 'l');

        if ($f->channel !== null) {
            $q->where('l.channel', $f->channel);
        }

        if ($f->storeId !== null) {
            $q->where('l.store_id', $f->storeId);
        }

        if ($f->cashierId !== null) {
            $q->where('l.cashier_id', $f->cashierId);
        }

        if ($f->categoryId !== null) {
            $q->where('l.category_id', $f->categoryId);
        }

        if ($f->unit !== null && $f->unit !== '') {
            $q->where('l.unit_name', $f->unit);
        }

        if ($f->paymentMethod !== null && $f->paymentMethod !== '') {
            $q->where('l.payment_method', $f->paymentMethod);
        }

        if ($f->timeFrom !== null || $f->timeTo !== null) {
            $time = self::sqlLocalTime('l.sold_at');
            $start = ($f->timeFrom ?? '00:00').':00';
            $end = ($f->timeTo ?? '23:59').':59';

            // 22:00–02:00 runs past midnight.
            $start <= $end
                ? $q->whereRaw("$time BETWEEN ? AND ?", [$start, $end])
                : $q->where(fn ($w) => $w->whereRaw("$time >= ?", [$start])->orWhereRaw("$time <= ?", [$end]));
        }

        if (trim($f->search) !== '') {
            $term = '%'.trim($f->search).'%';
            $q->where(fn ($w) => $w->where('l.product_name', 'like', $term)->orWhere('l.receipt', 'like', $term));
        }

        return $q;
    }

    // ── Summary tiles ────────────────────────────────────────────────

    /**
     * @return array<string, float|int|null>
     */
    public function summary(): array
    {
        $low = $this->filters->lowMargin;

        $row = $this->lines()
            ->selectRaw('COALESCE(SUM(l.net_total), 0) as sales')
            ->selectRaw('COALESCE(SUM(l.line_cost), 0) as cost')
            ->selectRaw('COALESCE(SUM(l.line_profit), 0) as profit')
            ->selectRaw('COALESCE(SUM(CASE WHEN l.line_cost IS NOT NULL THEN l.net_total END), 0) as costed_sales')
            ->selectRaw('SUM(CASE WHEN l.line_profit < 0 THEN 1 ELSE 0 END) as loss_lines')
            ->selectRaw('COALESCE(SUM(CASE WHEN l.line_profit < 0 THEN l.line_profit END), 0) as loss_naira')
            ->selectRaw('SUM(CASE WHEN l.line_profit >= 0 AND l.net_total > 0 AND l.line_profit * 100.0 < ? * l.net_total THEN 1 ELSE 0 END) as low_lines', [$low])
            ->selectRaw('SUM(CASE WHEN l.line_cost IS NULL THEN 1 ELSE 0 END) as no_cost_lines')
            ->selectRaw('COALESCE(SUM(CASE WHEN l.line_cost IS NULL THEN l.net_total END), 0) as no_cost_sales')
            ->selectRaw("COUNT(DISTINCT CASE WHEN l.channel = 'pos' THEN l.sale_id END) + COUNT(DISTINCT CASE WHEN l.channel = 'online' THEN l.sale_id END) as receipts")
            ->selectRaw('COUNT(*) as line_count')
            ->selectRaw('COUNT(DISTINCT l.product_id) as products')
            ->first();

        $costedSales = (float) $row->costed_sales;
        $profit = (float) $row->profit;
        $refunds = $this->refunds();

        return [
            'sales'         => round((float) $row->sales, 2),
            'cost'          => round((float) $row->cost, 2),
            'profit'        => round($profit, 2),
            'margin'        => $costedSales > 0 ? round($profit / $costedSales * 100, 1) : null,
            'loss_lines'    => (int) $row->loss_lines,
            'loss_naira'    => round(abs((float) $row->loss_naira), 2),
            'low_lines'     => (int) $row->low_lines,
            'no_cost_lines' => (int) $row->no_cost_lines,
            'no_cost_sales' => round((float) $row->no_cost_sales, 2),
            'receipts'      => (int) $row->receipts,
            'lines'         => (int) $row->line_count,
            'products'      => (int) $row->products,
            // Null when a filter makes refunds impossible to match up.
            'refunds'        => $refunds['refund'] ?? null,
            'refund_profit'  => $refunds['profit'] ?? null,
            'profit_after_refunds' => $refunds === null ? null : round($profit - $refunds['profit'], 2),
        ];
    }

    /**
     * Refunds given in the period against these branches: the money, and the
     * profit they took back (PosReturnCosts). Null when the filters narrow
     * below whole receipts.
     *
     * @return array{refund: float, costed_refund: float, cost: float, profit: float, no_cost_refund: float}|null
     */
    public function refunds(): ?array
    {
        $f = $this->filters;

        if ($f->narrowsLines()) {
            return null;
        }

        $stores = $f->storeId !== null ? [$f->storeId] : $f->storeIds;

        $returns = PosReturn::query()
            ->where('vendor_id', $f->vendorId)
            ->whereBetween('created_at', [$f->from, $f->to])
            ->when($stores !== null, fn ($q) => $q->whereIn(
                'original_sale_id',
                PosSale::query()->select('id')->whereIn('store_id', $stores ?: [0]),
            ))
            ->get();

        return PosReturnCosts::sum(PosReturnCosts::forReturns($returns));
    }

    // ── Tab 1: by product ────────────────────────────────────────────

    /** One row per product and unit sold, classified Loss / Low / No cost / OK. */
    public function productsQuery(?string $status = null, string $sort = 'profit', string $dir = 'asc'): Builder
    {
        $grouped = $this->lines()
            ->groupBy('l.product_id', 'l.unit_name')
            ->selectRaw('l.product_id, l.unit_name, MIN(l.product_name) as product')
            ->selectRaw('SUM(l.qty_sold) as qty')
            ->selectRaw('SUM(CASE WHEN l.line_cost IS NOT NULL THEN l.qty_sold END) as costed_qty')
            ->selectRaw('SUM(l.net_total) as sales')
            ->selectRaw('SUM(l.line_cost) as cost')
            ->selectRaw('SUM(l.line_profit) as profit')
            ->selectRaw('SUM(CASE WHEN l.line_cost IS NOT NULL THEN l.net_total END) as costed_sales')
            ->selectRaw('SUM(CASE WHEN l.line_cost IS NULL THEN 1 ELSE 0 END) as no_cost_lines')
            ->selectRaw('SUM(CASE WHEN l.line_profit < 0 THEN 1 ELSE 0 END) as loss_lines')
            ->selectRaw('COUNT(*) as line_count');

        $classified = DB::query()->fromSub($grouped, 'g')
            ->select('g.*')
            ->selectRaw('CASE WHEN g.qty > 0 THEN g.sales / g.qty END as avg_price')
            ->selectRaw('CASE WHEN g.costed_qty > 0 THEN g.cost / g.costed_qty END as avg_cost')
            ->selectRaw('CASE WHEN g.costed_sales > 0 THEN g.profit * 100.0 / g.costed_sales END as margin')
            ->selectRaw(
                "CASE WHEN COALESCE(g.costed_sales, 0) <= 0 AND g.cost IS NULL THEN 'no_cost'
                      WHEN g.profit < 0 THEN 'loss'
                      WHEN g.profit * 100.0 < ? * g.costed_sales THEN 'low'
                      ELSE 'ok' END as status",
                [$this->filters->lowMargin],
            );

        $q = DB::query()->fromSub($classified, 'c')->select('c.*');

        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $q->where('c.status', $status);
        }

        $sort = in_array($sort, self::PRODUCT_SORTS, true) ? $sort : 'profit';
        $dir = $dir === 'desc' ? 'desc' : 'asc';

        // Rows without a figure to sort by (no cost) go last either way.
        if (! in_array($sort, ['product', 'unit', 'qty', 'sales'], true)) {
            $q->orderByRaw("CASE WHEN c.$sort IS NULL THEN 1 ELSE 0 END");
        }

        return $q->orderBy($sort === 'unit' ? 'c.unit_name' : "c.$sort", $dir)
            ->orderBy('c.product')
            ->orderBy('c.unit_name');
    }

    /** How many product rows carry each status, for the chips. */
    public function statusCounts(): array
    {
        $counts = DB::query()->fromSub($this->productsQuery()->reorder(), 'x')
            ->groupBy('x.status')
            ->selectRaw('x.status, COUNT(*) as n')
            ->pluck('n', 'status');

        return collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])
            ->put('all', (int) $counts->sum())
            ->all();
    }

    /** Every sold line of one product in one unit, newest first. */
    public function productLines(int $productId, string $unitName): Builder
    {
        return $this->lines()
            ->where('l.product_id', $productId)
            ->where('l.unit_name', $unitName)
            ->select('l.*')
            ->orderByDesc('l.sold_at')
            ->orderByDesc('l.line_id');
    }

    // ── Tab 2: by sale ───────────────────────────────────────────────

    public function salesQuery(bool $lossOnly = false, string $sort = 'sold_at', string $dir = 'desc'): Builder
    {
        $grouped = $this->lines()
            ->groupBy('l.channel', 'l.sale_id', 'l.receipt', 'l.sold_at', 'l.cashier_id', 'l.payment_method')
            ->selectRaw('l.channel, l.sale_id, l.receipt, l.sold_at, l.cashier_id, l.payment_method')
            ->selectRaw('COUNT(*) as items')
            ->selectRaw('SUM(l.net_total) as total')
            ->selectRaw('SUM(l.line_cost) as cost')
            ->selectRaw('SUM(l.line_profit) as profit')
            ->selectRaw('SUM(CASE WHEN l.line_profit < 0 THEN 1 ELSE 0 END) as loss_lines')
            ->selectRaw('SUM(CASE WHEN l.line_cost IS NULL THEN 1 ELSE 0 END) as no_cost_lines');

        $q = DB::query()->fromSub($grouped, 's')->select('s.*');

        if ($lossOnly) {
            $q->where('s.loss_lines', '>', 0);
        }

        $sort = in_array($sort, self::SALE_SORTS, true) ? $sort : 'sold_at';

        return $q->orderBy("s.$sort", $dir === 'asc' ? 'asc' : 'desc')->orderByDesc('s.sale_id');
    }

    // ── Tab 3: price check (today's cost, for the sales still to come) ──

    /**
     * Every way a product would sell at or below cost right now, plus products
     * with no cost at all. Uses the product's CURRENT cost: it is about the
     * next sale, not the last one.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function priceCheck(): Collection
    {
        $f = $this->filters;

        $belowAnywhere = fn ($q) => $q
            ->whereRaw('products.price <= products.cost_price')
            ->orWhereRaw('products.wholesale_price IS NOT NULL AND products.wholesale_price > 0 AND products.wholesale_price <= products.cost_price')
            ->orWhereRaw('products.half_price IS NOT NULL AND products.half_price > 0 AND products.half_price * 2 <= products.cost_price')
            ->orWhereExists(fn ($u) => $u->from('product_units')
                ->whereColumn('product_units.product_id', 'products.id')
                ->where('product_units.is_base', false)
                ->where('product_units.is_active', true)
                ->where(fn ($p) => $p
                    ->whereRaw('product_units.price > 0 AND product_units.price <= products.cost_price * product_units.conversion_factor')
                    ->orWhereRaw('product_units.wholesale_price > 0 AND product_units.wholesale_price <= products.cost_price * product_units.conversion_factor')
                    ->orWhereRaw('product_units.half_price > 0 AND product_units.half_price * 2 <= products.cost_price * product_units.conversion_factor')));

        $products = Product::query()
            ->where('vendor_id', $f->vendorId)
            ->where('status', '!=', 'archived')
            ->when($f->storeIds !== null, fn ($q) => $q->whereIn('store_id', $f->storeIds ?: [0]))
            ->when($f->storeId !== null, fn ($q) => $q->where('store_id', $f->storeId))
            ->when($f->categoryId !== null, fn ($q) => $q->where('category_id', $f->categoryId))
            ->when(trim($f->search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($f->search).'%'))
            ->where(fn ($q) => $q
                ->whereNull('cost_price')
                ->orWhere('cost_price', '<=', 0)
                ->orWhere(fn ($c) => $c->where('cost_price', '>', 0)->where($belowAnywhere)))
            ->with('units')
            ->orderBy('name')
            ->get();

        $lastPurchase = DB::table('procurement_items')
            ->join('procurements', 'procurements.id', '=', 'procurement_items.procurement_id')
            ->where('procurements.vendor_id', $f->vendorId)
            ->where('procurements.status', Procurement::STATUS_APPROVED)
            ->whereIn('procurement_items.product_id', $products->pluck('id'))
            ->groupBy('procurement_items.product_id')
            ->selectRaw('procurement_items.product_id, MAX(procurements.approved_at) as last_at')
            ->pluck('last_at', 'product_id');

        return $products->flatMap(function (Product $product) use ($lastPurchase) {
            $last = $lastPurchase[$product->id] ?? null;

            if ((float) $product->cost_price <= 0) {
                return [[
                    'product_id' => $product->id, 'product' => $product->name,
                    'unit' => $product->base_unit ?: 'Piece', 'price_type' => 'retail',
                    'cost' => null, 'price' => round((float) $product->price, 2), 'difference' => null,
                    'status' => 'no_cost', 'last_purchase' => $last,
                ]];
            }

            return collect(PriceBelowCost::check($product))->map(fn (array $p) => [
                'product_id' => $product->id, 'product' => $product->name,
                'unit' => $p['unit'], 'price_type' => $p['price_type'],
                'cost' => $p['cost'], 'price' => $p['price'], 'difference' => $p['difference'],
                'status' => 'loss', 'last_purchase' => $last,
            ])->all();
        })
            ->filter(fn (array $row) => $this->filters->unit === null || $row['unit'] === $this->filters->unit)
            // Losses first, worst first; then products with no cost.
            ->sortBy(fn (array $row) => [$row['status'] === 'loss' ? 0 : 1, $row['difference'] ?? 0, $row['product']])
            ->values();
    }

    // ── Tab 4: price changes ─────────────────────────────────────────

    /**
     * Changes to cost and selling prices in the period, newest first. A cost
     * that went UP is flagged when some unit's selling price was not changed
     * after it — the usual way a crate ends up selling at a loss.
     */
    public function priceChangesQuery()
    {
        $f = $this->filters;

        return ProductPriceHistory::query()
            ->with(['product:id,name,base_unit,store_id,category_id', 'user:id,name'])
            ->where('vendor_id', $f->vendorId)
            ->whereBetween('changed_at', [$f->from, $f->to])
            ->when($f->storeIds !== null || $f->storeId !== null || $f->categoryId !== null || trim($f->search) !== '',
                fn ($q) => $q->whereHas('product', fn ($p) => $p
                    ->when($f->storeIds !== null, fn ($x) => $x->whereIn('store_id', $f->storeIds ?: [0]))
                    ->when($f->storeId !== null, fn ($x) => $x->where('store_id', $f->storeId))
                    ->when($f->categoryId !== null, fn ($x) => $x->where('category_id', $f->categoryId))
                    ->when(trim($f->search) !== '', fn ($x) => $x->where('name', 'like', '%'.trim($f->search).'%'))))
            ->orderByDesc('changed_at')
            ->orderByDesc('id');
    }

    /**
     * For each cost rise on this page: the units whose selling price has not
     * been changed since, keyed by history id.
     *
     * @param  iterable<ProductPriceHistory>  $rows
     * @return array<int, list<string>>
     */
    public function unchangedAfterCostRise(iterable $rows): array
    {
        $rises = collect($rows)->filter(fn (ProductPriceHistory $h) => $h->cost_changed
            && $h->new_cost !== null && (float) $h->new_cost > (float) ($h->old_cost ?? 0));

        if ($rises->isEmpty()) {
            return [];
        }

        $productIds = $rises->pluck('product_id')->unique();

        $later = ProductPriceHistory::query()
            ->whereIn('product_id', $productIds)
            ->where('price_changed', true)
            ->get(['id', 'product_id', 'product_unit_id', 'changed_at']);

        $products = Product::query()->whereIn('id', $productIds)->with('units')->get()->keyBy('id');

        $out = [];

        foreach ($rises as $rise) {
            $product = $products->get($rise->product_id);

            if (! $product) {
                continue;
            }

            $changedSince = $later
                ->where('product_id', $rise->product_id)
                ->filter(fn ($h) => $h->changed_at >= $rise->changed_at)
                ->map(fn ($h) => $h->product_unit_id ?? 'base');

            $units = collect([['key' => 'base', 'name' => $product->base_unit ?: 'Piece']])
                ->concat($product->units->where('is_base', false)->where('is_active', true)
                    ->map(fn ($u) => ['key' => $u->id, 'name' => $u->name]));

            $missing = $units->reject(fn ($u) => $changedSince->contains($u['key']))->pluck('name')->values()->all();

            if ($missing !== []) {
                $out[$rise->id] = $missing;
            }
        }

        return $out;
    }

    // ── Helpers ─────────────────────────────────────────────────────

    /** Paginates a query builder the same way on every tab. */
    public static function paginate(Builder $query, int $perPage, int $page): LengthAwarePaginator
    {
        $total = DB::query()->fromSub((clone $query)->reorder(), 'x')->count();

        return new LengthAwarePaginator(
            $query->forPage($page, $perPage)->get(),
            $total,
            $perPage,
            $page,
        );
    }

    /** Cashier names for a set of rows, keyed by id. */
    public static function cashierNames(iterable $rows): array
    {
        $ids = collect($rows)->pluck('cashier_id')->filter()->unique();

        return $ids->isEmpty() ? [] : User::whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /** SQL for the Lagos wall-clock time (HH:MM:SS) of a stored UTC timestamp. */
    public static function sqlLocalTime(string $column): string
    {
        $tz = config('reporting.timezone', 'Africa/Lagos');
        $now = now();
        $seconds = $now->copy()->setTimezone($tz)->getOffset() - $now->copy()->setTimezone(config('app.timezone', 'UTC'))->getOffset();

        return DB::connection()->getDriverName() === 'sqlite'
            ? sprintf("TIME(%s, '%+d seconds')", $column, $seconds)
            : sprintf('TIME(%s + INTERVAL %d SECOND)', $column, $seconds);
    }
}

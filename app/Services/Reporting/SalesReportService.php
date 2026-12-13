<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemStoreAllocation;
use App\Models\PosDebtPayment;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\Store;
use App\Support\Pos\BusinessDate;
use App\Support\Quantity;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// One definition of what a store earned, used by every dashboard widget and the
// reports page. Before this existed each widget rolled its own query and they
// disagreed: one summed whole-basket order totals (including other vendors'
// items), another summed this vendor's lines, and none of them counted POS
// sales at all.
//
// A store earns from two places that live in separate tables:
//   online → order_items (a marketplace order can span several vendors, so the
//            vendor's share is always the line items, never orders.total_amount)
//   POS    → pos_sales / pos_sale_items
//
// Money definitions used throughout:
//   revenue = net of discounts, EXCLUDING VAT. VAT is collected for the
//             government, not earned, so counting it would overstate the store.
//   cost    = what the goods really cost: the delivery batches they were
//             drawn from (pos_sale_items.line_cost; order_items.cost_total),
//             falling back to unit_cost × quantity only for a line with no
//             batch cost. Never today's cost price: a restock must not
//             rewrite what an old sale earned.
//   profit  = earned on the lines that HAVE a cost. A line with no cost is
//             neither 0% nor 100% profit: its money is reported separately as
//             no_cost_revenue and left out of profit and margin.
//   refunds = money back AND the cost of the returned goods taken back, at the
//             rate the sale booked (PosReturnCosts), on the day of the refund.
class SalesReportService
{
    /**
     * An online sale counts when its revenue is recorded — the moment the money
     * is in hand: Paystack and wallet orders at payment, pay-on-delivery when
     * GadgetPlug records the payment received — and on that date, the same
     * basis as the Financial Report (orders.revenue_recognized_at). Not by
     * status: a paid order that is packed or with the rider is still a sale,
     * and a delivered pay-on-delivery order is not one until it is paid for.
     *
     * A recorded sale that was later cancelled is left out: its revenue was
     * reversed, so it was never earned.
     */
    private static function recordedOnline($query, CarbonInterface $from, CarbonInterface $to)
    {
        return $query
            ->whereNotNull('orders.revenue_recognized_at')
            ->whereBetween('orders.revenue_recognized_at', [$from, $to])
            ->where('orders.status', '!=', 'cancelled');
    }

    // Shared by the totals and the per-day series so the stat cards and the
    // chart can never disagree about what a naira of revenue or cost is.
    private const ONLINE_REVENUE_SQL = 'COALESCE(SUM(order_items.quantity * order_items.unit_price), 0)';

    // The batch cost written when the order was dispatched, else the cost
    // saved when it was ordered; zero is "no cost".
    private const ONLINE_COST_SQL = 'COALESCE(SUM(CASE WHEN order_items.cost_total > 0 THEN order_items.cost_total WHEN order_items.unit_cost > 0 THEN order_items.quantity * order_items.unit_cost END), 0)';

    private const ONLINE_COSTED_REVENUE_SQL = 'COALESCE(SUM(CASE WHEN order_items.cost_total > 0 OR order_items.unit_cost > 0 THEN order_items.quantity * order_items.unit_price END), 0)';

    // The allocated equivalents of the two above: same money definition, but
    // measured in the units a branch actually supplied.
    // Allocations are in stock (base) units; a line sold in a bigger unit
    // (a Buyo crate) is priced and costed per that unit, so the allocation is
    // turned back into sold units first.
    private const ALLOCATED_REVENUE_SQL = 'COALESCE(SUM(order_item_store_allocations.quantity * 1.0 / 1 * order_items.unit_price), 0)';

    private const ALLOCATED_COST_SQL = 'COALESCE(SUM(CASE WHEN order_items.cost_total > 0 THEN order_items.cost_total * order_item_store_allocations.quantity * 1.0 / NULLIF(order_items.quantity * 1, 0) WHEN order_items.unit_cost > 0 THEN order_item_store_allocations.quantity * 1.0 / 1 * order_items.unit_cost END), 0)';

    private const ALLOCATED_COSTED_REVENUE_SQL = 'COALESCE(SUM(CASE WHEN order_items.cost_total > 0 OR order_items.unit_cost > 0 THEN order_item_store_allocations.quantity * 1.0 / 1 * order_items.unit_price END), 0)';

    private const POS_REVENUE_SQL = 'COALESCE(SUM(subtotal - discount_amount), 0)';

    // How a shop sale can be settled once split sales are broken into their legs.
    // 'debt' is goods out on credit, not money in; the views say so.
    public const SALE_TENDERS = ['cash', 'card', 'bank_transfer', 'debt'];

    // Read from the figures SaleLineCosting saved on each line.
    private const POS_COST_SQL = 'COALESCE(SUM(pos_sale_items.line_cost), 0)';

    private const POS_PROFIT_SQL = 'COALESCE(SUM(pos_sale_items.line_profit), 0)';

    private const POS_COSTED_REVENUE_SQL = 'COALESCE(SUM(CASE WHEN pos_sale_items.line_cost IS NOT NULL THEN pos_sale_items.net_total END), 0)';

    // Lines with no cost, or whose cost is only today's price filled in later.
    private const POS_ESTIMATED_SQL = "SUM(CASE WHEN pos_sale_items.line_cost IS NULL OR pos_sale_items.cost_source = 'backfilled_current' THEN 1 ELSE 0 END)";

    public function summary(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): array
    {
        $online = $this->onlineTotals($vendorId, $from, $to, $storeId);
        $pos = $this->posTotals($vendorId, $from, $to, $storeId);

        $revenue = $online['revenue'] + $pos['revenue'];
        $cost = $online['cost'] + $pos['cost'];
        $profit = $online['profit'] + $pos['profit'];
        $noCost = $online['no_cost_revenue'] + $pos['no_cost_revenue'];
        $costedRevenue = $revenue - $noCost;

        return [
            'revenue' => $revenue,
            'cost' => $cost,
            'profit' => round($profit, 2),
            // Margin on the sales that have a cost: the only ones whose
            // profit is known.
            'margin' => $costedRevenue > 0 ? ($profit / $costedRevenue) * 100 : 0.0,
            // Sales whose cost is unknown, left out of profit and margin.
            'no_cost_revenue' => round($noCost, 2),
            'no_cost_lines' => $online['no_cost_lines'] + $pos['no_cost_lines'],
            'refunds' => $pos['refunds'],
            'orders' => $online['orders'] + $pos['orders'],
            'units' => $online['units'] + $pos['units'],
            'online_revenue' => $online['revenue'],
            'pos_revenue' => $pos['revenue'],
            // True when a sold line has no cost, or a cost filled in later
            // from today's price, so the profit is not the whole story.
            'cost_is_estimated' => $online['estimated'] || $pos['estimated'],
        ];
    }

    public function channelBreakdown(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): array
    {
        $summary = $this->summary($vendorId, $from, $to, $storeId);

        return [
            'Online' => $summary['online_revenue'],
            'Shop' => $summary['pos_revenue'],
        ];
    }

    /**
     * Revenue and profit per day across the range, with empty days filled in as
     * zero so the chart shows a continuous line rather than skipping gaps.
     *
     * Grouped in SQL rather than by calling summary() once per day, which would
     * fire hundreds of queries on a long range. The money expressions are shared
     * with the totals above via the same private helpers, so the chart and the
     * stat cards cannot drift apart.
     *
     * @return array{labels: array<string>, revenue: array<float>, profit: array<float>}
     */
    public function dailySeries(int $vendorId, CarbonInterface $from, CarbonInterface $to): array
    {
        $onlineByDay = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('order_items.vendor_id', $vendorId)
            ->tap(fn ($q) => self::recordedOnline($q, $from, $to))
            ->groupBy(DB::raw($onlineDay = BusinessDate::sqlDate('orders.revenue_recognized_at')))
            ->selectRaw($onlineDay.' as day')
            ->selectRaw(self::ONLINE_REVENUE_SQL.' as revenue')
            ->selectRaw(self::ONLINE_COSTED_REVENUE_SQL.' - '.self::ONLINE_COST_SQL.' as profit')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $posByDay = PosSale::query()
            ->where('vendor_id', $vendorId)
            ->where('status', '!=', 'voided')
            ->whereBetween(DB::raw('COALESCE(completed_at, created_at)'), [$from, $to])
            ->groupBy(DB::raw($posDay = BusinessDate::sqlDate('COALESCE(completed_at, created_at)')))
            ->selectRaw($posDay.' as day')
            ->selectRaw(self::POS_REVENUE_SQL.' as revenue')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $posProfitByDay = PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.vendor_id', $vendorId)
            ->where('pos_sales.status', '!=', 'voided')
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$from, $to])
            ->groupBy(DB::raw($posCostDay = BusinessDate::sqlDate('COALESCE(pos_sales.completed_at, pos_sales.created_at)')))
            ->selectRaw($posCostDay.' as day')
            ->selectRaw(self::POS_PROFIT_SQL.' as profit')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $refundsByDay = PosReturn::query()
            ->where('vendor_id', $vendorId)
            ->whereBetween('created_at', [$from, $to])
            ->groupBy(DB::raw($refundDay = BusinessDate::sqlDate('created_at')))
            ->selectRaw($refundDay.' as day')
            ->selectRaw('COALESCE(SUM(refund_amount), 0) as refunds')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $labels = [];
        $revenueSeries = [];
        $profitSeries = [];

        // Walked in Lagos, the days the rows above were grouped by. The bounds
        // arrive in UTC, where today's midnight is still yesterday.
        $tz = config('reporting.timezone', 'Africa/Lagos');

        // The profit each day's refunds took back: money returned less the
        // cost of the goods that came back onto the shelf.
        $returnProfitByDay = PosReturnCosts::forReturns(PosReturnCosts::query($vendorId, $from, $to)->get())
            ->groupBy(fn (array $row) => $row['return']->created_at->copy()->setTimezone($tz)->format('Y-m-d'))
            ->map(fn (Collection $rows) => (float) $rows->sum('profit'));

        foreach (CarbonPeriod::create($from->copy()->setTimezone($tz)->startOfDay(), $to->copy()->setTimezone($tz)->startOfDay()) as $day) {
            $key = $day->format('Y-m-d');

            $revenue = (float) ($onlineByDay[$key]->revenue ?? 0)
                + max(0.0, (float) ($posByDay[$key]->revenue ?? 0) - (float) ($refundsByDay[$key]->refunds ?? 0));

            $profit = (float) ($onlineByDay[$key]->profit ?? 0)
                + (float) ($posProfitByDay[$key]->profit ?? 0)
                - (float) ($returnProfitByDay[$key] ?? 0);

            $labels[] = $day->format('j M');
            $revenueSeries[] = round($revenue, 2);
            $profitSeries[] = round($profit, 2);
        }

        return ['labels' => $labels, 'revenue' => $revenueSeries, 'profit' => $profitSeries];
    }

    /**
     * Every cashier's POS contribution for the period, so the owner can see
     * all their staff's sales in one place rather than only a store-wide total.
     * Online orders have no cashier — a customer places those directly.
     *
     * @return Collection<int, array{cashier_id: int, cashier_name: string, orders: int, revenue: float}>
     */
    public function cashierBreakdown(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): Collection
    {
        return PosSale::query()
            ->join('users', 'users.id', '=', 'pos_sales.cashier_id')
            ->where('pos_sales.vendor_id', $vendorId)
            ->where('pos_sales.status', '!=', 'voided')
            ->when($storeId, fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$from, $to])
            ->groupBy('pos_sales.cashier_id', 'users.name')
            ->selectRaw('pos_sales.cashier_id as cashier_id, users.name as cashier_name')
            ->selectRaw(self::POS_REVENUE_SQL.' as revenue')
            ->selectRaw('COUNT(*) as orders')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($row) => [
                'cashier_id' => (int) $row->cashier_id,
                'cashier_name' => $row->cashier_name,
                'orders' => (int) $row->orders,
                'revenue' => (float) $row->revenue,
            ]);
    }

    /**
     * How shop customers paid over the period, by tender, GROSS of VAT — the
     * money that changed hands, not the revenue figure above it. The two differ
     * by VAT and refunds, and the view says so rather than letting them be
     * compared as if they were the same number.
     *
     * A split sale is counted under its real legs from pos_sale_payments, not as
     * a "split" bucket, and its change comes off the cash leg because change is
     * always handed back in cash — the same rules CashDrawer uses, so this
     * cannot disagree with what the cashier is asked to hand over.
     *
     * 'debt' is goods that left on credit: a sale, but not money received.
     * Refunds and debt repayments are reported beside the tenders rather than
     * netted into them, so a quiet day of sales with a big repayment still
     * reads as what it was.
     *
     * @return array{
     *     sales: array{cash: float, card: float, bank_transfer: float, debt: float},
     *     refunds: array<string, float>,
     *     repayments: array{cash: float, card: float, bank_transfer: float},
     * }
     */
    public function paymentBreakdown(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): array
    {
        $byMethod = fn (Collection $rows): Collection => $rows
            ->groupBy('method')
            ->map(fn (Collection $group) => round((float) $group->sum('amount'), 2));

        $tendered = $byMethod($this->tenderRows($vendorId, $from, $to, $storeId));
        $collected = $byMethod($this->repaymentRows($vendorId, $from, $to, $storeId));

        $sales = [];

        foreach (self::SALE_TENDERS as $method) {
            $sales[$method] = (float) ($tendered[$method] ?? 0);
        }

        $refunds = $byMethod($this->refundRows($vendorId, $from, $to, $storeId))
            ->filter(fn (float $amount) => $amount > 0)
            ->all();

        $repayments = [];

        foreach (PosDebtPayment::METHODS as $method) {
            $repayments[$method] = (float) ($collected[$method] ?? 0);
        }

        return ['sales' => $sales, 'refunds' => $refunds, 'repayments' => $repayments];
    }

    /**
     * paymentBreakdown() one trading day at a time, oldest first, for the
     * Payment Methods report. Built from the same rows, so the days always add
     * up to the period total. Days with no shop money in or out are left out.
     *
     * @return Collection<int, array{
     *     date: string,
     *     sales: array{cash: float, card: float, bank_transfer: float, debt: float},
     *     repayments: float,
     *     refunds: float,
     * }>
     */
    public function dailyPayments(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): Collection
    {
        $tendered = $this->tenderRows($vendorId, $from, $to, $storeId)->groupBy('day');
        $collected = $this->repaymentRows($vendorId, $from, $to, $storeId)->groupBy('day');
        $refunded = $this->refundRows($vendorId, $from, $to, $storeId)->groupBy('day');

        return $tendered->keys()
            ->merge($collected->keys())
            ->merge($refunded->keys())
            ->unique()
            ->sort()
            ->values()
            ->map(function (string $day) use ($tendered, $collected, $refunded): array {
                $rows = $tendered->get($day, collect());
                $sales = [];

                foreach (self::SALE_TENDERS as $method) {
                    $sales[$method] = round((float) $rows->where('method', $method)->sum('amount'), 2);
                }

                return [
                    'date' => $day,
                    'sales' => $sales,
                    'repayments' => round((float) $collected->get($day, collect())->sum('amount'), 2),
                    'refunds' => round((float) $refunded->get($day, collect())->sum('amount'), 2),
                ];
            });
    }

    /**
     * Shop takings by trading day and tender. A split sale contributes one row
     * per leg, and its change comes off the day's cash once per sale.
     *
     * @return Collection<int, object{day: string, method: string, amount: float}>
     */
    private function tenderRows(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId): Collection
    {
        $completedAt = 'COALESCE(pos_sales.completed_at, pos_sales.created_at)';
        $day = BusinessDate::sqlDate($completedAt);

        $direct = PosSale::query()
            ->where('pos_sales.vendor_id', $vendorId)
            ->where('pos_sales.status', '!=', 'voided')
            ->where('pos_sales.payment_method', '!=', 'split')
            ->when($storeId, fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->whereBetween(DB::raw($completedAt), [$from, $to])
            ->groupBy(DB::raw($day), 'pos_sales.payment_method')
            ->selectRaw($day.' as day')
            ->selectRaw('pos_sales.payment_method as method')
            ->selectRaw('COALESCE(SUM(pos_sales.total), 0) as amount')
            ->toBase()
            ->get();

        $split = PosSalePayment::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_payments.pos_sale_id')
            ->where('pos_sales.vendor_id', $vendorId)
            ->where('pos_sales.status', '!=', 'voided')
            ->where('pos_sales.payment_method', 'split')
            ->when($storeId, fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->whereBetween(DB::raw($completedAt), [$from, $to])
            ->groupBy(DB::raw($day), 'pos_sale_payments.method')
            ->selectRaw($day.' as day')
            ->selectRaw('pos_sale_payments.method as method')
            ->selectRaw('COALESCE(SUM(pos_sale_payments.amount), 0) as amount')
            ->toBase()
            ->get();

        // Change on a split sale is handed back in cash, once per sale. Taking
        // it off every cash leg (as this did before 2026-12-13) took it twice
        // from a sale with two cash legs. Subtracted from the day's cash as its
        // own row, the same way CashDrawer and CashUpExpectation count it.
        $splitChange = PosSale::query()
            ->where('pos_sales.vendor_id', $vendorId)
            ->where('pos_sales.status', '!=', 'voided')
            ->where('pos_sales.payment_method', 'split')
            ->where('pos_sales.change_given', '>', 0)
            ->when($storeId, fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->whereBetween(DB::raw($completedAt), [$from, $to])
            ->groupBy(DB::raw($day))
            ->selectRaw($day.' as day')
            ->selectRaw("'cash' as method")
            ->selectRaw('-1 * COALESCE(SUM(pos_sales.change_given), 0) as amount')
            ->toBase()
            ->get();

        return $direct->concat($split)->concat($splitChange);
    }

    /**
     * Refunds by trading day and refund method. Dated by when the money went
     * back, and tied to a branch through the sale it reverses — the same rules
     * posTotals() nets revenue by.
     *
     * @return Collection<int, object{day: string, method: string, amount: float}>
     */
    private function refundRows(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId): Collection
    {
        $day = BusinessDate::sqlDate('pos_returns.created_at');

        return PosReturn::query()
            ->where('pos_returns.vendor_id', $vendorId)
            ->whereBetween('pos_returns.created_at', [$from, $to])
            ->when($storeId, fn ($q) => $q->whereIn(
                'pos_returns.original_sale_id',
                PosSale::query()->select('id')->where('store_id', $storeId),
            ))
            ->groupBy(DB::raw($day), 'pos_returns.refund_method')
            ->selectRaw($day.' as day')
            ->selectRaw('pos_returns.refund_method as method')
            ->selectRaw('COALESCE(SUM(pos_returns.refund_amount), 0) as amount')
            ->toBase()
            ->get();
    }

    /**
     * Old debts paid back, by trading day and method. collected_at is already
     * a trading date, not a timestamp, so it is compared against the Lagos days
     * the window covers rather than shifted.
     *
     * @return Collection<int, object{day: string, method: string, amount: float}>
     */
    private function repaymentRows(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId): Collection
    {
        return PosDebtPayment::query()
            ->where('vendor_id', $vendorId)
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereBetween('collected_at', [BusinessDate::of($from), BusinessDate::of($to)])
            ->groupBy(DB::raw('DATE(collected_at)'), 'method')
            ->selectRaw('DATE(collected_at) as day')
            ->selectRaw('method')
            ->selectRaw('COALESCE(SUM(amount), 0) as amount')
            ->toBase()
            ->get();
    }

    /**
     * How many online orders exist in this period, by status — including the
     * ones that don't count toward revenue yet ('pending'/'confirmed'/
     * 'cancelled'). Revenue can legitimately read ₦0 for online while orders
     * are still sitting unpaid/undelivered; this is what lets the owner see
     * why, instead of wondering if orders are being missed entirely.
     *
     * @return array<string, int>
     */
    public function onlineOrderStatusBreakdown(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): array
    {
        return Order::query()
            ->whereHas('items', fn ($q) => $q->where('vendor_id', $vendorId)
                ->when($storeId, fn ($i) => $i->whereHas(
                    'storeAllocations',
                    fn ($a) => $a->where('store_id', $storeId),
                )))
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as count')
            ->pluck('count', 'status')
            ->all();
    }

    /**
     * What each branch took in the period, newest-first by revenue.
     *
     * One summary() per branch rather than one grouped query: the money
     * definition lives in summary(), and duplicating it here in GROUP BY form
     * is how the per-branch figures would drift from the totals above them. A
     * vendor has a handful of branches, so the extra queries are cheap.
     *
     * The rows can sum to less than the vendor total, because an online line
     * fulfilled without an allocation belongs to no branch. That difference is
     * reported as its own row rather than hidden or blamed on a branch.
     *
     * @return Collection<int, array{store_id: ?int, store_name: string, orders: int, units: int, revenue: float}>
     */
    public function storeBreakdown(int $vendorId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $rows = Store::query()
            ->where('vendor_id', $vendorId)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(function (Store $store) use ($vendorId, $from, $to): array {
                $summary = $this->summary($vendorId, $from, $to, $store->id);

                return [
                    'store_id' => $store->id,
                    'store_name' => $store->name,
                    'orders' => $summary['orders'],
                    'units' => $summary['units'],
                    'revenue' => $summary['revenue'],
                ];
            })
            ->sortByDesc('revenue')
            ->values();

        $total = $this->summary($vendorId, $from, $to);
        $gap = $total['revenue'] - $rows->sum('revenue');

        // Guarded against floating-point dust rather than > 0, or a rounding
        // remainder of a fraction of a kobo would show as a phantom row.
        if ($gap > 0.01) {
            $rows->push([
                'store_id' => null,
                'store_name' => 'Not tied to a branch',
                'orders' => max(0, $total['orders'] - $rows->sum('orders')),
                'units' => max(0, $total['units'] - $rows->sum('units')),
                'revenue' => $gap,
            ]);
        }

        return $rows;
    }

    /**
     * Best sellers across both channels, ranked by revenue.
     */
    public function topProducts(int $vendorId, CarbonInterface $from, CarbonInterface $to, int $limit = 10, ?int $storeId = null): Collection
    {
        $online = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('order_items.vendor_id', $vendorId)
            ->when($storeId, fn ($q) => $q->whereHas(
                'storeAllocations',
                fn ($a) => $a->where('store_id', $storeId),
            ))
            ->tap(fn ($q) => self::recordedOnline($q, $from, $to))
            ->groupBy('order_items.product_id', 'products.name')
            ->selectRaw('order_items.product_id, products.name as name')
            ->selectRaw('SUM(order_items.quantity) as units')
            ->selectRaw('SUM(order_items.quantity * order_items.unit_price) as revenue')
            ->selectRaw(self::ONLINE_COSTED_REVENUE_SQL.' - '.self::ONLINE_COST_SQL.' as profit')
            ->get();

        $pos = PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->join('products', 'products.id', '=', 'pos_sale_items.product_id')
            ->where('pos_sales.vendor_id', $vendorId)
            ->where('pos_sales.status', '!=', 'voided')
            ->when($storeId, fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$from, $to])
            ->groupBy('pos_sale_items.product_id', 'products.name')
            ->selectRaw('pos_sale_items.product_id, products.name as name')
            ->selectRaw('SUM(pos_sale_items.quantity) as units')
            // After its share of any whole-cart discount, so these rows add up
            // to what the receipts took.
            ->selectRaw('SUM(COALESCE(pos_sale_items.net_total, pos_sale_items.total)) as revenue')
            ->selectRaw(self::POS_PROFIT_SQL.' as profit')
            ->get();

        return $online->concat($pos)
            ->groupBy('product_id')
            ->map(function (Collection $rows) {
                return [
                    'name' => $rows->first()->name,
                    'units' => (int) $rows->sum('units'),
                    'revenue' => (float) $rows->sum('revenue'),
                    // Profit on the units that have a cost.
                    'profit' => (float) $rows->sum('profit'),
                ];
            })
            ->sortByDesc('revenue')
            ->take($limit)
            ->values();
    }

    private function onlineTotals(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): array
    {
        // An online line has no branch of its own — what a branch supplied is
        // recorded in order_item_store_allocations. So a per-branch figure
        // reads the allocations and prices the ALLOCATED units, or a line split
        // between two branches would credit each with the whole amount.
        //
        // Vendor-wide deliberately reads the lines instead: a line that was
        // never reserved through ReserveStockAction has no allocation at all,
        // and joining here would drop its revenue entirely. The consequence is
        // that the branches can sum to slightly less than the vendor total —
        // that gap is unattributed fulfilment, and storeBreakdown() shows it
        // rather than quietly assigning it to a branch.
        $base = $storeId === null
            ? OrderItem::query()
                ->selectRaw(self::ONLINE_REVENUE_SQL.' as revenue')
                ->selectRaw(self::ONLINE_COST_SQL.' as cost')
                ->selectRaw(self::ONLINE_COSTED_REVENUE_SQL.' as costed_revenue')
                ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units')
            : OrderItemStoreAllocation::query()
                ->join('order_items', 'order_items.id', '=', 'order_item_store_allocations.order_item_id')
                ->where('order_item_store_allocations.store_id', $storeId)
                ->selectRaw(self::ALLOCATED_REVENUE_SQL.' as revenue')
                ->selectRaw(self::ALLOCATED_COST_SQL.' as cost')
                ->selectRaw(self::ALLOCATED_COSTED_REVENUE_SQL.' as costed_revenue')
                ->selectRaw('COALESCE(SUM(order_item_store_allocations.quantity), 0) as units');

        $row = $base
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('order_items.vendor_id', $vendorId)
            ->tap(fn ($q) => self::recordedOnline($q, $from, $to))
            ->selectRaw('COUNT(DISTINCT order_items.order_id) as orders')
            ->selectRaw('SUM(CASE WHEN COALESCE(order_items.cost_total, 0) <= 0 AND COALESCE(order_items.unit_cost, 0) <= 0 THEN 1 ELSE 0 END) as estimated')
            ->first();

        return [
            'revenue' => (float) $row->revenue,
            'cost' => (float) $row->cost,
            'profit' => (float) $row->costed_revenue - (float) $row->cost,
            'no_cost_revenue' => (float) $row->revenue - (float) $row->costed_revenue,
            'no_cost_lines' => (int) $row->estimated,
            'units' => Quantity::of($row->units),
            'orders' => (int) $row->orders,
            'estimated' => ((int) $row->estimated) > 0,
        ];
    }

    private function posTotals(int $vendorId, CarbonInterface $from, CarbonInterface $to, ?int $storeId = null): array
    {
        // Sale-level for money: subtotal/discount live on the sale, and a
        // cart-wide discount has no line to belong to.
        // completed_at is what the till recorded; created_at is only when the row
        // reached the server, which for an offline sale can be days later.
        $sales = PosSale::query()
            ->where('vendor_id', $vendorId)
            ->where('status', '!=', 'voided')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereBetween(DB::raw('COALESCE(completed_at, created_at)'), [$from, $to])
            ->selectRaw(self::POS_REVENUE_SQL.' as revenue')
            ->selectRaw('COUNT(*) as orders')
            ->first();

        // Line-level for cost and units.
        $items = PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.vendor_id', $vendorId)
            ->where('pos_sales.status', '!=', 'voided')
            ->when($storeId, fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$from, $to])
            ->selectRaw(self::POS_COST_SQL.' as cost')
            ->selectRaw(self::POS_PROFIT_SQL.' as profit')
            ->selectRaw(self::POS_COSTED_REVENUE_SQL.' as costed_revenue')
            ->selectRaw('SUM(CASE WHEN pos_sale_items.line_cost IS NULL THEN 1 ELSE 0 END) as no_cost_lines')
            ->selectRaw('COALESCE(SUM(pos_sale_items.quantity), 0) as units')
            ->selectRaw(self::POS_ESTIMATED_SQL.' as estimated')
            ->first();

        // Refunds take back the money AND the cost of the goods that came back
        // onto the shelf, at the rate the sale booked.
        $refunds = PosReturnCosts::totals($vendorId, $from, $to, $storeId);

        $revenue = (float) $sales->revenue;

        return [
            'revenue' => max(0.0, $revenue - $refunds['refund']),
            'cost' => (float) $items->cost - $refunds['cost'],
            'profit' => (float) $items->profit - $refunds['profit'],
            'no_cost_revenue' => max(0.0, $revenue - (float) $items->costed_revenue - $refunds['no_cost_refund']),
            'no_cost_lines' => (int) $items->no_cost_lines,
            'refunds' => $refunds['refund'],
            'units' => Quantity::of($items->units),
            'orders' => (int) $sales->orders,
            'estimated' => ((int) $items->estimated) > 0,
        ];
    }
}

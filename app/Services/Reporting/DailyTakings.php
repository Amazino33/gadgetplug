<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Models\OrderItem;
use App\Models\PosDebtPayment;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\Store;
use App\Models\Vendor;
use App\Services\Cash\CashDrawer;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonInterface;

/**
 * One trading day's money per branch, the way an owner counts it: cash in the
 * drawer, POS (card and transfer, both digital), online orders, and on the side
 * what was sold on credit and what old debt was paid back.
 *
 * Cash is CashDrawer's figure (cash given minus change, the cash part of a
 * split, cash refunds paid back out), less the cash debt repayments it also
 * counts, so the WhatsApp summary and the cash-up screens never disagree about
 * a drawer. Debt repaid is reported on its own line instead.
 *
 * POS is card plus transfer: the sale's own tender, or the legs of a split,
 * less card and transfer refunds paid that day. Refunds are dated when the
 * money went back, like CashDrawer: a refund today for last week's sale comes
 * off today.
 *
 * Money figures include VAT: they are what was collected, not what was earned.
 * The profit section of the summary reads the P&L instead.
 */
class DailyTakings
{
    /**
     * @return array{
     *     branches: list<array{name: string, sales: int, cash: float, pos: float, online: float, total: float, credit: float, debt_cash: float, debt_pos: float, refunds: float}>,
     *     unattributed_online: float,
     *     all: array{sales: int, cash: float, pos: float, online: float, total: float, credit: float, debt_cash: float, debt_pos: float, refunds: float}
     * }
     */
    public function forDay(Vendor $vendor, CarbonInterface $date): array
    {
        [$from, $to] = BusinessDate::boundsFor($date->toDateString());
        $day = $date->toDateString();

        $branches = Store::query()
            ->where('vendor_id', $vendor->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (Store $store): array => $this->branch($vendor->id, $store, $from, $to, $day))
            ->all();

        $online = StoreSalesQuery::onlineTotals($vendor->id, null, $from, $to);
        $allocatedOnline = array_sum(array_column($branches, 'online'));

        // Online lines that no branch supplied (see StoreSalesQuery): named,
        // not silently dropped, so the branches plus this add up to the whole.
        $unattributed = round(max(0.0, $online['revenue'] - $allocatedOnline), 2);

        $all = ['sales' => 0, 'cash' => 0.0, 'pos' => 0.0, 'online' => 0.0, 'total' => 0.0, 'credit' => 0.0, 'debt_cash' => 0.0, 'debt_pos' => 0.0, 'refunds' => 0.0];

        foreach ($branches as $branch) {
            foreach ($all as $key => $value) {
                $all[$key] = $value + $branch[$key];
            }
        }

        $all['online'] += $unattributed;
        $all['total'] += $unattributed;

        foreach ($all as $key => $value) {
            $all[$key] = is_float($value) ? round($value, 2) : $value;
        }

        return ['branches' => $branches, 'unattributed_online' => $unattributed, 'all' => $all];
    }

    /** The day's whole takings (cash + POS + online), for "vs last week". */
    public function totalFor(Vendor $vendor, CarbonInterface $date): float
    {
        return $this->forDay($vendor, $date)['all']['total'];
    }

    /**
     * Best sellers of the day by amount (excluding VAT), till and online together.
     *
     * @return list<array{name: string, quantity: int, amount: float}>
     */
    public function topProducts(Vendor $vendor, CarbonInterface $date, int $limit = 3): array
    {
        [$from, $to] = BusinessDate::boundsFor($date->toDateString());

        $rows = [];

        // A voided or fully refunded sale did not really sell anything
        // (ProductCatalogue counts sold the same way).
        $pos = PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.vendor_id', $vendor->id)
            ->whereIn('pos_sales.status', ['completed', 'partial_refund'])
            ->whereBetween('pos_sales.completed_at', [$from, $to])
            ->groupBy('pos_sale_items.product_id')
            ->selectRaw('pos_sale_items.product_id, MAX(pos_sale_items.product_name) as name')
            ->selectRaw('COALESCE(SUM(pos_sale_items.quantity), 0) as quantity, COALESCE(SUM(pos_sale_items.total), 0) as amount')
            ->get();

        foreach ($pos as $row) {
            $rows[(int) $row->product_id] = ['name' => (string) $row->name, 'quantity' => (int) $row->quantity, 'amount' => (float) $row->amount];
        }

        $online = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.vendor_id', $vendor->id)
            ->whereNotNull('orders.revenue_recognized_at')
            ->whereBetween('orders.revenue_recognized_at', [$from, $to])
            ->where('orders.status', '!=', 'cancelled')
            ->with('product')
            ->get(['order_items.*']);

        foreach ($online as $item) {
            $id = (int) $item->product_id;
            $rows[$id] ??= ['name' => $item->internalName(), 'quantity' => 0, 'amount' => 0.0];
            $rows[$id]['quantity'] += (int) $item->quantity;
            $rows[$id]['amount'] += (float) $item->quantity * (float) $item->unit_price;
        }

        usort($rows, fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        return array_values(array_filter(
            array_slice($rows, 0, $limit),
            fn (array $row): bool => $row['amount'] > 0,
        ));
    }

    /**
     * @return array{name: string, sales: int, cash: float, pos: float, online: float, total: float, credit: float, debt_cash: float, debt_pos: float, refunds: float}
     */
    private function branch(int $vendorId, Store $store, CarbonInterface $from, CarbonInterface $to, string $day): array
    {
        $debts = PosDebtPayment::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $store->id)
            ->whereDate('collected_at', $day)
            ->groupBy('method')
            ->selectRaw('method, COALESCE(SUM(amount), 0) as amount')
            ->pluck('amount', 'method');

        // Same bounds CashDrawer::tillDebtRepaymentsIn() uses, so taking it
        // back out of the drawer figure removes exactly what it put in.
        $drawer = CashDrawer::takingsIn($vendorId, $store->id, null, $from, $to);
        $debtCashInDrawer = CashDrawer::tillDebtRepaymentsIn($vendorId, $store->id, null, $from, $to);
        $cash = $drawer - $debtCashInDrawer;

        $tenders = $this->digitalTenders($store->id, $from, $to);

        $refunds = PosReturn::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_returns.original_sale_id')
            ->where('pos_returns.vendor_id', $vendorId)
            ->where('pos_sales.store_id', $store->id)
            ->whereBetween('pos_returns.created_at', [$from, $to])
            ->groupBy('pos_returns.refund_method')
            ->selectRaw('pos_returns.refund_method as method, COALESCE(SUM(pos_returns.refund_amount), 0) as amount')
            ->pluck('amount', 'method');

        $pos = $tenders['card'] + $tenders['bank_transfer']
            - (float) ($refunds['card'] ?? 0) - (float) ($refunds['bank_transfer'] ?? 0);

        $online = StoreSalesQuery::onlineTotals($vendorId, $store->id, $from, $to);

        $tillSales = PosSale::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $store->id)
            ->where('status', '!=', 'voided')
            ->whereBetween('completed_at', [$from, $to])
            ->count();

        $cash = round($cash, 2);
        $pos = round($pos, 2);
        $onlineAmount = round($online['revenue'], 2);

        return [
            'name' => $store->name,
            'sales' => $tillSales + $online['orders'],
            'cash' => $cash,
            'pos' => $pos,
            'online' => $onlineAmount,
            'total' => round($cash + $pos + $onlineAmount, 2),
            'credit' => round($tenders['debt'], 2),
            'debt_cash' => round((float) ($debts['cash'] ?? 0), 2),
            'debt_pos' => round((float) ($debts['card'] ?? 0) + (float) ($debts['bank_transfer'] ?? 0), 2),
            'refunds' => round((float) collect($refunds)->sum(), 2),
        ];
    }

    /**
     * Card, transfer and credit taken at a branch's tills. A plain sale carries
     * its tender on the sale row; a split or credit sale writes payment rows
     * (the same two sources StoreAccountCloseBalance::tendersByMethod reads).
     *
     * @return array{card: float, bank_transfer: float, debt: float}
     */
    private function digitalTenders(int $storeId, CarbonInterface $from, CarbonInterface $to): array
    {
        $plain = PosSale::query()
            ->where('store_id', $storeId)
            ->where('status', '!=', 'voided')
            ->whereBetween('completed_at', [$from, $to])
            ->whereIn('payment_method', ['card', 'bank_transfer'])
            ->groupBy('payment_method')
            ->selectRaw('payment_method, COALESCE(SUM(total), 0) as amount')
            ->pluck('amount', 'payment_method');

        $legs = PosSalePayment::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_payments.pos_sale_id')
            ->where('pos_sales.store_id', $storeId)
            ->where('pos_sales.status', '!=', 'voided')
            ->whereBetween('pos_sales.completed_at', [$from, $to])
            ->whereIn('pos_sale_payments.method', ['card', 'bank_transfer', 'debt'])
            ->groupBy('pos_sale_payments.method')
            ->selectRaw('pos_sale_payments.method, COALESCE(SUM(pos_sale_payments.amount), 0) as amount')
            ->pluck('amount', 'method');

        return [
            'card' => (float) ($plain['card'] ?? 0) + (float) ($legs['card'] ?? 0),
            'bank_transfer' => (float) ($plain['bank_transfer'] ?? 0) + (float) ($legs['bank_transfer'] ?? 0),
            'debt' => (float) ($legs['debt'] ?? 0),
        ];
    }
}

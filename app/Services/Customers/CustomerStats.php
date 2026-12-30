<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Models\PosCustomer;
use App\Models\PosSale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * What each customer has spent, how often they come, and what they owe —
 * always worked out from the sales and the ledger, never stored.
 *
 * pos_customers.total_spent / total_transactions used to be kept by hand and
 * drifted (a return never took anything off). These figures cannot drift: they
 * are the sales.
 *
 * The figures are computed in a derived table named pos_customers, so to every
 * caller they are ordinary columns — a list can filter, sort and search on them
 * with plain where() and orderBy(), which MySQL will not allow on a select alias.
 */
class CustomerStats
{
    /** Everything on pos_customers except the old hand-kept totals. */
    private const COLUMNS = [
        'id', 'vendor_id', 'client_ref', 'name', 'phone', 'email', 'address', 'shop_location', 'notes',
        'credit_limit', 'points_balance', 'is_active', 'created_at', 'updated_at', 'deleted_at',
    ];

    /**
     * This vendor's customers, each with:
     *   total_spent   counted sales, less anything since returned
     *   visits        number of counted sales
     *   last_visit_at when the latest counted sale was completed
     *   amount_owed   the debt ledger balance
     */
    public static function query(int $vendorId): Builder
    {
        // Net of returns per sale: a partial refund keeps the sale but takes
        // back what was handed back.
        $spent = PosSale::query()
            ->selectRaw('COALESCE(SUM(pos_sales.total - COALESCE((SELECT SUM(pos_returns.refund_amount) FROM pos_returns WHERE pos_returns.original_sale_id = pos_sales.id), 0)), 0)')
            ->whereColumn('pos_sales.customer_id', 'pos_customers.id')
            ->where('pos_sales.vendor_id', $vendorId)
            ->whereIn('pos_sales.status', PosCustomer::COUNTED_SALE_STATUSES);

        $inner = PosCustomer::query()
            // The outer query applies the soft-delete scope, so callers keep
            // withTrashed() / onlyTrashed() working as normal.
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->where('pos_customers.vendor_id', $vendorId)
            ->select(array_map(fn ($c) => "pos_customers.{$c}", self::COLUMNS))
            ->selectSub($spent, 'total_spent')
            ->withCount(['countedSales as visits' => fn ($q) => $q->where('pos_sales.vendor_id', $vendorId)])
            ->withMax(['countedSales as last_visit_at' => fn ($q) => $q->where('pos_sales.vendor_id', $vendorId)], 'completed_at')
            ->withSum('ledgerEntries as amount_owed', 'amount');

        return PosCustomer::query()
            ->fromSub($inner, 'pos_customers')
            ->select('pos_customers.*');
    }

    /** One customer of this vendor, with the figures above. */
    public static function find(int $vendorId, int $customerId, bool $withTrashed = false): ?PosCustomer
    {
        return self::query($vendorId)
            ->when($withTrashed, fn (Builder $q) => $q->withTrashed())
            ->whereKey($customerId)
            ->first();
    }

    /**
     * The spend a customer needs to be in this shop's top 10% of buyers.
     *
     * A share rather than a fixed count, so "top spenders" means the same thing
     * to a kiosk with forty regulars as to a supermarket with four thousand.
     * Null when nobody has bought anything yet.
     */
    public static function topSpenderThreshold(int $vendorId): ?float
    {
        $buyers = self::query($vendorId)->where('total_spent', '>', 0)->count();

        if ($buyers === 0) {
            return null;
        }

        $value = self::query($vendorId)
            ->where('total_spent', '>', 0)
            ->orderByDesc('total_spent')
            ->offset(max(1, (int) ceil($buyers * 0.1)) - 1)
            ->limit(1)
            ->value('total_spent');

        return $value === null ? null : (float) $value;
    }
}

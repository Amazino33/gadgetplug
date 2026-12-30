<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosReturn;
use App\Models\PosSale;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A shop's customers as its tills keep them, for finding with no signal.
 *
 * The same figures as CustomerStats, worked out for one page of customers at a
 * time: a till reads the whole list, and CustomerStats would work every
 * customer's figures out again for each page of it.
 */
class TillCustomers
{
    /** @return Collection<int, array<string, mixed>> the next page, by id */
    public function page(int $vendorId, int $afterId, int $limit): Collection
    {
        return $this->rows($vendorId, $this->shown($vendorId)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id'));
    }

    /** How many customers a till should be holding. */
    public function count(int $vendorId): int
    {
        return $this->shown($vendorId)->count();
    }

    /**
     * Customers touched since a moment: edited, or whose sales, returns or
     * account moved. Includes ones a till must now drop.
     *
     * @return Collection<int, int>
     */
    public function touchedSince(int $vendorId, CarbonInterface $from): Collection
    {
        return PosCustomer::withTrashed()->where('vendor_id', $vendorId)->where('updated_at', '>=', $from)->pluck('id')
            ->merge(PosSale::where('vendor_id', $vendorId)->whereNotNull('customer_id')->where('updated_at', '>=', $from)->pluck('customer_id'))
            ->merge(PosReturn::where('vendor_id', $vendorId)->whereNotNull('customer_id')->where('updated_at', '>=', $from)->pluck('customer_id'))
            ->merge(PosCustomerLedgerEntry::where('vendor_id', $vendorId)->where('created_at', '>=', $from)->pluck('pos_customer_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * @param  iterable<int>  $ids
     * @return Collection<int, array<string, mixed>> only those the till shows
     */
    public function rows(int $vendorId, iterable $ids): Collection
    {
        $customers = $this->shown($vendorId)->whereIn('id', collect($ids)->all())->orderBy('id')->get();

        if ($customers->isEmpty()) {
            return collect();
        }

        $keys = $customers->modelKeys();

        $returned = PosReturn::query()
            ->selectRaw('original_sale_id, SUM(refund_amount) as refunded')
            ->where('vendor_id', $vendorId)
            ->whereIn('customer_id', $keys)
            ->groupBy('original_sale_id');

        // Spend is net of what came back, as CustomerStats has it.
        $sales = DB::table('pos_sales')
            ->leftJoinSub($returned, 'r', 'r.original_sale_id', '=', 'pos_sales.id')
            ->where('pos_sales.vendor_id', $vendorId)
            ->whereIn('pos_sales.customer_id', $keys)
            ->whereIn('pos_sales.status', PosCustomer::COUNTED_SALE_STATUSES)
            ->groupBy('pos_sales.customer_id')
            ->selectRaw('pos_sales.customer_id, COUNT(*) as visits, SUM(pos_sales.total - COALESCE(r.refunded, 0)) as spent, MAX(pos_sales.completed_at) as last_visit')
            ->get()
            ->keyBy('customer_id');

        $owed = PosCustomerLedgerEntry::whereIn('pos_customer_id', $keys)
            ->groupBy('pos_customer_id')
            ->selectRaw('pos_customer_id, SUM(amount) as owed')
            ->pluck('owed', 'pos_customer_id');

        return $customers->map(function (PosCustomer $c) use ($sales, $owed) {
            $s = $sales->get($c->id);

            return [
                'id'            => $c->id,
                'vendor_id'     => (int) $c->vendor_id,
                'client_ref'    => $c->client_ref,
                'name'          => $c->name,
                'phone'         => $c->phone,
                'email'         => $c->email,
                'created_at'    => $c->created_at?->toIso8601String(),
                'visits'        => (int) ($s->visits ?? 0),
                'total_spent'   => round((float) ($s->spent ?? 0), 2),
                'last_visit_at' => isset($s->last_visit) ? \Carbon\CarbonImmutable::parse($s->last_visit, 'UTC')->toIso8601String() : null,
                'amount_owed'   => round((float) ($owed[$c->id] ?? 0), 2),
                'credit_limit'  => $c->credit_limit === null ? null : (float) $c->credit_limit,
            ];
        })->values();
    }

    /** This shop's customers, less the deleted and the ones hidden from tills. */
    private function shown(int $vendorId)
    {
        return PosCustomer::query()->where('vendor_id', $vendorId)->where('is_active', true);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The people at a branch, for Stock Take: who may count there (pick up a
 * branch task, sign in on that branch's QR with a code).
 *
 * Members of the shop who reach the branch (StockTakeAccess) and hold
 * perform_stock_takes there. The owner and the platform admin are not
 * listed: they reach every branch but are not the branch's counters.
 */
final class StockTakeStaff
{
    /** @return Collection<int, User> */
    public static function countersAt(Store $store): Collection
    {
        $vendor = $store->vendor;

        return $vendor->users()
            ->get()
            ->reject(fn (User $user) => $vendor->isOwner($user) || $user->isSuperAdmin())
            ->filter(fn (User $user) => StockTakeAccess::canPerform($user, (int) $vendor->id, (int) $store->id))
            ->values();
    }
}

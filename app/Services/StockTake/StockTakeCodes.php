<?php

declare(strict_types=1);

namespace App\Services\StockTake;

use App\Models\StockTakeCode;
use App\Models\StockTakeCounter;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Signing in on a branch's QR with a 6-digit code (Phase 5).
 *
 * Two kinds of people sign in there: counters (no panel at all, codes in
 * stock_take_counters) and staff who count (perform_stock_takes at the
 * branch, codes in stock_take_codes, panel kept). The branch's page lists
 * only that branch's people. Either way: five wrong codes lock that person
 * for five minutes, and every wrong code is in the activity log.
 *
 * A code session is confined to Stock Take (ConfineCountingCodeSession).
 */
final class StockTakeCodes
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 5;

    private const WRONG = 'That name and code do not match. Check them and try again.';

    /**
     * The people who may sign in on this branch's QR, as [value, name]:
     * "c{counter id}" for counters, "s{user id}" for staff with a code.
     *
     * @return Collection<int, array{value: string, name: string}>
     */
    public static function peopleAt(Store $store): Collection
    {
        $counters = StockTakeCounter::query()
            ->where('vendor_id', $store->vendor_id)
            ->where('is_active', true)
            ->whereHas('user.stores', fn ($query) => $query->whereKey($store->id))
            ->get(['id', 'name'])
            ->map(fn (StockTakeCounter $counter) => ['value' => 'c'.$counter->id, 'name' => $counter->name]);

        $withCode = StockTakeCode::query()->where('vendor_id', $store->vendor_id)->pluck('user_id')->flip();

        $staff = StockTakeStaff::countersAt($store)
            ->reject(fn (User $user) => $user->isCounter() || ! $withCode->has($user->id))
            ->map(fn (User $user) => ['value' => 's'.$user->id, 'name' => $user->name]);

        return $counters->concat($staff)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * Give a staff member a counting code (or a new one: the old one stops
     * working). Returns the code, shown once and kept nowhere.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function give(User $by, Vendor $vendor, User $staff): string
    {
        $stores = $vendor->stores()->get()->filter(fn (Store $store) => StockTakeAccess::canPerform($staff, (int) $vendor->id, (int) $store->id));

        if ($staff->isCounter() || $stores->isEmpty()) {
            throw ValidationException::withMessages(['user' => "{$staff->name} does not count stock at any branch here."]);
        }

        if (! $stores->contains(fn (Store $store) => StockTakeAccess::canManageCounters($by, (int) $vendor->id, (int) $store->id))) {
            throw new AuthorizationException('You cannot give counting codes at their branch.');
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        StockTakeCode::updateOrCreate(
            ['vendor_id' => $vendor->id, 'user_id' => $staff->id],
            ['code_hash' => Hash::make($code), 'failed_attempts' => 0, 'locked_until' => null, 'created_by' => $by->id],
        );

        return $code;
    }

    /** Take a staff member's code away. */
    public function remove(User $by, Vendor $vendor, User $staff): void
    {
        $storeId = $vendor->defaultStore?->id;

        if (! $storeId || ! StockTakeAccess::canManageCounters($by, (int) $vendor->id, (int) $storeId)) {
            throw new AuthorizationException('You cannot manage counting codes for this shop.');
        }

        StockTakeCode::query()->where('vendor_id', $vendor->id)->where('user_id', $staff->id)->delete();
    }

    /**
     * Check a person and a code at a branch. Returns the user to sign in.
     *
     * @throws ValidationException
     */
    public function attempt(Store $store, string $who, string $code): User
    {
        $kind = substr($who, 0, 1);
        $id = (int) substr($who, 1);

        if (! in_array($who, self::peopleAt($store)->pluck('value')->all(), true)) {
            $this->logWrong($store, null, 'not on this branch\'s list');

            throw ValidationException::withMessages(['code' => self::WRONG]);
        }

        if ($kind === 'c') {
            try {
                return app(StockTakeCounters::class)->attempt($store->vendor, $id, $code);
            } catch (ValidationException $e) {
                $this->logWrong($store, StockTakeCounter::find($id)?->user, 'counter');

                throw $e;
            }
        }

        $row = StockTakeCode::query()->where('vendor_id', $store->vendor_id)->where('user_id', $id)->with('user')->first();

        if (! $row || ! $row->user) {
            throw ValidationException::withMessages(['code' => self::WRONG]);
        }

        if ($row->isLocked()) {
            $minutes = max(1, (int) ceil(now()->diffInSeconds($row->locked_until) / 60));

            throw ValidationException::withMessages([
                'code' => "Too many wrong codes. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').', or ask your manager.',
            ]);
        }

        if (! Hash::check($code, $row->code_hash)) {
            $failed = $row->failed_attempts + 1;
            $locks = $failed >= self::MAX_ATTEMPTS;

            $row->update($locks
                ? ['failed_attempts' => 0, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)]
                : ['failed_attempts' => $failed]);

            $this->logWrong($store, $row->user, $locks ? 'locked out' : 'staff');

            if ($locks) {
                app(StockTakeMessages::class)->lockedOutSafely($store->vendor, $store, $row->user);
            }

            throw ValidationException::withMessages(['code' => self::WRONG]);
        }

        $row->update(['failed_attempts' => 0, 'locked_until' => null, 'last_signed_in_at' => now()]);

        return $row->user;
    }

    private function logWrong(Store $store, ?User $user, string $what): void
    {
        activity('stock_take_sign_in')
            ->performedOn($store)
            ->withProperties([
                'vendor_id' => $store->vendor_id,
                'store_id' => $store->id,
                'user_id' => $user?->id,
                'kind' => $what,
                'ip' => request()->ip(),
            ])
            ->log('Wrong counting code'.($user ? ' for '.$user->name : ''));
    }
}

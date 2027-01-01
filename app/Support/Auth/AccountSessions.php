<?php

namespace App\Support\Auth;

use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Inventory\TillStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Where a person is signed in, and ending it.
 *
 * Two kinds of sign-in exist. Browsers (the shop panel, the website) are rows
 * in the sessions table. Tills sign in with a PIN and get an API token instead,
 * which never expires on its own: until now a till stayed signed in through a
 * password change, and nothing but the cashier pressing "log out" ended it.
 *
 * Ending a till's token does not lose anything on it. Sales waiting to go up
 * live in the till's own storage and are sent after the next PIN sign-in.
 */
class AccountSessions
{
    /**
     * Browsers other than the one making this request. A "remember me" cookie
     * would sign a closed browser straight back in, so that is cut too.
     */
    public static function endOtherBrowsers(User $user, ?string $keepSessionId = null): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId))
            ->delete();
    }

    /** Every till this person is signed in to, in every shop. */
    public static function endTills(User $user): int
    {
        return $user->tokens()->delete();
    }

    /**
     * Only the tills in one shop's branches: someone removed from one shop
     * may still work at another, and that shop's tills are none of this one's
     * business.
     */
    public static function endTillsFor(User $user, Vendor $vendor): int
    {
        $abilities = Store::query()
            ->where('vendor_id', $vendor->id)
            ->pluck('id')
            ->map(fn ($id) => TillStore::ability((int) $id))
            ->all();

        if ($abilities === []) {
            return 0;
        }

        return $user->tokens()
            ->get()
            ->filter(fn ($token) => array_intersect($abilities, (array) $token->abilities) !== [])
            ->each(fn ($token) => $token->delete())
            ->count();
    }

    /** How many places this person is signed in, for My Account. */
    public static function counts(User $user, ?string $currentSessionId = null): array
    {
        $browsers = config('session.driver') === 'database'
            ? DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->when($currentSessionId, fn ($q) => $q->where('id', '!=', $currentSessionId))
                ->count()
            : null;

        return [
            'other_browsers' => $browsers,
            'tills' => $user->tokens()->count(),
        ];
    }

    /**
     * After a password is changed, by whoever and however: every other
     * browser and every till signs in again with the new one. The browser that
     * made the change (if any) is kept signed in.
     */
    public static function afterPasswordChange(User $user, ?string $keepSessionId = null): void
    {
        self::endOtherBrowsers($user, $keepSessionId);
        self::endTills($user);
    }
}

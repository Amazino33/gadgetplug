<?php

declare(strict_types=1);

namespace App\Services\Cash;

use App\Models\CashBackfillWindow;
use App\Models\CashSubmission;
use App\Models\PosSale;
use App\Models\Store;
use App\Models\User;
use App\Services\Auth\StorePermission;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which days a handover may be copied in from the paper cash book.
 *
 * A day before the branch's first live handover: the book was the only record
 * then, so copying it in fills a gap and overwrites nothing. A later day only
 * inside a window the owner opened. Once a branch records handovers live, the
 * book must not be a second, quieter way to say cash was handed over.
 *
 * Days are Lagos days (Y-m-d). Never a day that has not happened yet.
 */
final class CashBackfillRules
{
    /** The Lagos day of the branch's first live handover, or null if it has had none. */
    public static function firstLiveDate(Store $store): ?string
    {
        $first = CashSubmission::query()
            ->where('store_id', $store->id)
            ->live()
            ->min('handed_at');

        return $first ? BusinessDate::of(CarbonImmutable::parse($first, 'UTC')) : null;
    }

    /** @return Collection<int, CashBackfillWindow> */
    public static function openWindows(Store $store): Collection
    {
        return CashBackfillWindow::query()
            ->where('store_id', $store->id)
            ->open()
            ->orderBy('from_date')
            ->get();
    }

    /**
     * Why a handover cannot be copied in for this day, or null when it can.
     */
    public static function refusal(Store $store, string $date): ?string
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, BusinessDate::timezone());

        if ($day === false || $day->format('Y-m-d') !== $date) {
            return 'Pick the day from the cash book.';
        }

        if ($date > BusinessDate::today()) {
            return 'That day has not happened yet.';
        }

        $firstLive = self::firstLiveDate($store);

        if ($firstLive === null || $date < $firstLive) {
            return null;
        }

        if (self::openWindows($store)->contains(fn (CashBackfillWindow $window) => $window->covers($date))) {
            return null;
        }

        return sprintf(
            'Handovers at this branch have been recorded live since %s. To copy in a book entry for %s, ask the owner to open that day.',
            CarbonImmutable::parse($firstLive)->format('j M Y'),
            $day->format('j M Y'),
        );
    }

    /** One sentence for the page: which days are open for copying in now. */
    public static function describe(Store $store): string
    {
        $firstLive = self::firstLiveDate($store);

        $base = $firstLive === null
            ? 'This branch has no live handovers yet, so any past day can be copied in from the cash book.'
            : 'Days before '.CarbonImmutable::parse($firstLive)->format('j M Y').' (the first live handover) can be copied in from the cash book.';

        $windows = self::openWindows($store)->map(fn (CashBackfillWindow $w) => sprintf(
            '%s – %s (open until %s)',
            $w->from_date->format('j M'),
            $w->to_date->format('j M Y'),
            $w->open_until->copy()->setTimezone(BusinessDate::timezone())->format('j M, g:ia'),
        ));

        return $windows->isEmpty()
            ? $base
            : $base.' The owner has also opened: '.$windows->implode('; ').'.';
    }

    /**
     * Who the book can say handed cash over at this branch: anyone who may
     * hand cash over here now, and anyone who has rung a sale here (so staff
     * who have since left can still be named). Never the owner, who confirms
     * these entries and cannot also be one of the people on them.
     *
     * @return Collection<int, User>
     */
    public static function possibleSubmitters(Store $store): Collection
    {
        $vendor = $store->vendor;

        $current = $vendor->users()->get()
            ->filter(fn (User $user) => StorePermission::allows($user, (int) $vendor->id, (int) $store->id, 'submit_cash'));

        $cashierIds = PosSale::query()
            ->where('store_id', $store->id)
            ->whereNotNull('cashier_id')
            ->distinct()
            ->pluck('cashier_id');

        return $current
            ->merge(User::whereIn('id', $cashierIds)->get())
            ->unique('id')
            ->reject(fn (User $user) => (int) $user->id === (int) $vendor->user_id)
            ->sortBy('name')
            ->values();
    }
}

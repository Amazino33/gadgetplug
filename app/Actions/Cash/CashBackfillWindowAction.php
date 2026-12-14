<?php

declare(strict_types=1);

namespace App\Actions\Cash;

use App\Models\CashBackfillWindow;
use App\Models\Store;
use App\Models\User;
use App\Support\Pos\BusinessDate;
use RuntimeException;

/**
 * The owner opens days for copying handovers in from the cash book, on days
 * the branch was already recording handovers live — or closes them again.
 *
 * Owner only: opening a day lets the book add handovers beside the live record,
 * and only the person whose money it is decides that.
 */
class CashBackfillWindowAction
{
    public const MAX_OPEN_DAYS = 30;

    public function open(User $owner, Store $store, string $fromDate, string $toDate, int $openForDays, ?string $note = null): CashBackfillWindow
    {
        $this->guardOwner($owner, $store);

        if ($fromDate > $toDate) {
            throw new RuntimeException('The first day has to come before the last.');
        }

        if ($toDate > BusinessDate::today()) {
            throw new RuntimeException('Only days that have already happened can be opened.');
        }

        if ($openForDays < 1 || $openForDays > self::MAX_OPEN_DAYS) {
            throw new RuntimeException('Keep it open for 1 to '.self::MAX_OPEN_DAYS.' days.');
        }

        return CashBackfillWindow::create([
            'vendor_id' => $store->vendor_id,
            'store_id' => $store->id,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'open_until' => now()->addDays($openForDays),
            'note' => filled($note) ? trim($note) : null,
            'opened_by' => $owner->id,
        ]);
    }

    public function close(User $owner, CashBackfillWindow $window): CashBackfillWindow
    {
        $this->guardOwner($owner, $window->store);

        if (! $window->isOpen()) {
            return $window;
        }

        $window->update(['closed_at' => now(), 'closed_by' => $owner->id]);

        return $window;
    }

    private function guardOwner(User $user, Store $store): void
    {
        if ((int) $store->vendor?->user_id !== (int) $user->id) {
            throw new RuntimeException('Only the owner can open or close days for the cash book.');
        }
    }
}

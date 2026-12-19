<?php

declare(strict_types=1);

namespace App\Actions\CashUp;

use App\Models\PosSession;
use App\Models\PosZReport;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A manager puts a cashier's day back to trading after it was cashed up by
 * mistake.
 *
 * The count is otherwise frozen the moment it is submitted, and that stays the
 * rule. This is the one exception, and the only way it can be used is narrow:
 *
 *  - today only. A past day reopened on the server would never reach a till,
 *    which only ever trades today;
 *  - before approval. Approval posts the difference to the ledger, and that
 *    is final;
 *  - before anybody explained the difference. An explanation is made against
 *    the count, and is append-only, so it cannot be set aside with it;
 *  - never your own day, unless you are a super admin. Counting, seeing the
 *    difference and then recounting until it balances is exactly what a frozen
 *    count exists to stop.
 *
 * Nothing is lost. The count being set aside goes into the activity log with
 * who reopened it and why, and the session says who reopened it on its card.
 * The till finds out on its own and goes back to selling under the same float;
 * the next cash-up measures the whole day again from scratch.
 */
class ReopenCashUpAction
{
    public function execute(PosSession $session, User $manager, string $reason): PosSession
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('Say why this day is being reopened.');
        }

        if ((int) $session->cashier_id === $manager->id && ! $manager->isSuperAdmin()) {
            throw new RuntimeException('You cannot reopen your own day. Ask another manager.');
        }

        if (! self::isManager($manager, (int) $session->vendor_id)) {
            throw new RuntimeException('Only a manager can reopen a day.');
        }

        if ($blocker = $session->reopenBlocker()) {
            throw new RuntimeException($blocker);
        }

        return DB::transaction(function () use ($session, $manager, $reason) {
            $setAside = $session->only([
                'counted_cash', 'counted_terminal', 'expected_cash', 'expected_terminal',
                'cash_variance', 'terminal_variance', 'notes', 'closed_at',
            ]);

            // Past the model, deliberately: its guard is what keeps a submitted
            // count from changing, and this is the one place allowed to undo
            // one. Conditional on the status, so an approval landing at the
            // same moment wins and this changes nothing.
            $updated = PosSession::query()
                ->whereKey($session->id)
                ->where('status', PosSession::STATUS_PENDING_REVIEW)
                ->update([
                    'status' => PosSession::STATUS_OPEN,
                    'counted_cash' => null,
                    'counted_terminal' => null,
                    'closing_float' => null,
                    'expected_cash' => null,
                    'expected_terminal' => null,
                    'cash_variance' => null,
                    'terminal_variance' => null,
                    'breakdown' => null,
                    'notes' => null,
                    'closed_at' => null,
                    // So the till's next close is taken as a new count rather
                    // than answered as a replay of the one set aside.
                    'close_idempotency_key' => null,
                    'reopened_at' => now(),
                    'reopened_by' => $manager->id,
                    'reopen_reason' => $reason,
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                throw new RuntimeException('This day was approved or changed a moment ago. Refresh and look again.');
            }

            // The slip printed for the count being set aside. Left in place it
            // would go on reporting that count's difference for a day that is
            // trading again; the next cash-up writes a fresh one.
            PosZReport::where('pos_session_id', $session->id)->delete();

            $session->refresh();

            activity()->causedBy($manager)
                ->performedOn($session)
                ->withProperties([
                    'reason' => $reason,
                    'set_aside' => array_map(
                        fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value,
                        $setAside,
                    ),
                ])
                ->tap(fn ($a) => $a->vendor_id = $session->vendor_id)
                ->log('Reopened till session');

            return $session;
        });
    }

    /**
     * The same people who review a cash-up: an owner, anyone trusted with
     * other people's money (receive_cash), and super admins.
     */
    public static function isManager(User $user, int $vendorId): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return Vendor::find($vendorId)?->isOwner($user) === true
            || $user->hasVendorPermission($vendorId, 'receive_cash');
    }
}

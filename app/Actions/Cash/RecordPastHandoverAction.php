<?php

declare(strict_types=1);

namespace App\Actions\Cash;

use App\Models\CashSubmission;
use App\Models\Store;
use App\Models\User;
use App\Services\Auth\StorePermission;
use App\Services\Cash\CashBackfillRules;
use App\Support\Pos\BusinessDate;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Copy one handover in from the paper cash book.
 *
 * Written exactly as the book has it: the day, the amount, who handed it over
 * and who took it. No expected figure is worked out or shown — the book is
 * copied blind, and the statement compares it with the system afterwards.
 *
 * It starts pending, and only the owner can confirm or dispute it
 * (ResolveCashSubmissionAction). Until then it is "recorded, awaiting
 * confirmation" and does not reduce what anybody is told they still hold.
 *
 * Only for a day before the branch's first live handover, or a day the owner
 * opened (CashBackfillRules).
 */
class RecordPastHandoverAction
{
    public function execute(
        User $recorder,
        Store $store,
        User $handedBy,
        string $date,
        float $amount,
        ?User $handedTo = null,
        ?string $handedToName = null,
        ?string $note = null,
    ): CashSubmission {
        StorePermission::authorize($recorder, (int) $store->vendor_id, (int) $store->id, 'record_past_handovers');

        $amount = round($amount, 2);
        $handedToName = filled($handedToName) ? mb_substr(trim($handedToName), 0, 120) : null;

        if ($amount <= 0) {
            throw new RuntimeException('Enter the amount the book says was handed over.');
        }

        if (! CashBackfillRules::possibleSubmitters($store)->contains('id', $handedBy->id)) {
            throw new RuntimeException($handedBy->name.' did not work at this branch, or is the owner. The owner confirms these entries, so cannot be one of the people on them.');
        }

        if ($handedTo === null && $handedToName === null) {
            throw new RuntimeException('Say who the book says took the cash.');
        }

        if ($handedTo !== null && (int) $handedTo->id === (int) $handedBy->id) {
            throw new RuntimeException('Cash has to be handed to somebody else.');
        }

        if ($refusal = CashBackfillRules::refusal($store, $date)) {
            throw new RuntimeException($refusal);
        }

        // Filed at midday on the book's day: the book gives a day, not a time.
        [$dayStart] = BusinessDate::boundsFor($date);
        $handedAt = $dayStart->addHours(12);

        return DB::transaction(function () use ($recorder, $store, $handedBy, $handedTo, $handedToName, $note, $amount, $handedAt, $date) {
            // One entry at a time per branch, so the same book line typed in
            // twice at once cannot slip past the duplicate check below.
            Store::whereKey($store->id)->lockForUpdate()->first();

            $twin = CashSubmission::query()
                ->where('store_id', $store->id)
                ->backfilled()
                ->where('submitted_by', $handedBy->id)
                ->where('handed_at', $handedAt)
                ->where('amount', $amount)
                ->where('status', '!=', CashSubmission::STATUS_DISPUTED)
                ->first();

            if ($twin) {
                throw new RuntimeException(sprintf(
                    'This line is already copied in (%s: ₦%s from %s on %s).',
                    $twin->reference,
                    number_format($amount, 2),
                    $handedBy->name,
                    $date,
                ));
            }

            return CashSubmission::create([
                'vendor_id' => $store->vendor_id,
                'store_id' => $store->id,
                'submitted_by' => $handedBy->id,
                'received_by' => $handedTo?->id,
                'handed_to_name' => $handedTo ? null : $handedToName,
                'amount' => $amount,
                'expected_amount' => null,
                'reason' => filled($note) ? trim($note) : null,
                'status' => CashSubmission::STATUS_PENDING,
                'source' => CashSubmission::SOURCE_BACKFILL,
                'handed_at' => $handedAt,
                'recorded_by' => $recorder->id,
            ]);
        });
    }
}

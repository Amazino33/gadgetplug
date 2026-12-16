<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\CashSubmission;
use App\Models\Store;
use App\Support\Pos\BusinessDate;

/**
 * Every handover in the period copied in from the paper cash book, one line
 * each, with where it stands with the owner and what the owner wrote.
 *
 * Section D shows these per day as totals; this list is what a finalised
 * statement freezes, so the copy on paper says which book lines the owner had
 * confirmed, disputed or not yet answered when it was signed.
 */
final class StatementBookLines
{
    /** @return list<array<string, mixed>> */
    public function for(Store $store, StatementPeriod $period): array
    {
        return CashSubmission::query()
            ->where('store_id', $store->id)
            ->backfilled()
            ->handedBetween($period->from, $period->to)
            ->with(['submitter:id,name', 'receiver:id,name', 'recorder:id,name', 'reviewer:id,name', 'resolver:id,name'])
            ->orderBy('handed_at')
            ->orderBy('id')
            ->get()
            ->map(fn (CashSubmission $row) => [
                'id' => $row->id,
                'date' => BusinessDate::of($row->handed_at),
                'amount' => round((float) $row->amount, 2),
                'handed_by' => $row->submitter?->name,
                'handed_to' => $row->receiverName(),
                'recorded_by' => $row->recorder?->name,
                'recorded_on' => BusinessDate::of($row->created_at),
                // pending | confirmed | disputed | resolved
                'status' => $row->status,
                'outcome' => $row->resolution_outcome,
                'answered_by' => $row->resolver?->name ?? $row->reviewer?->name,
                'staff_note' => $row->reason,
                'owner_note' => collect([$row->confirm_note, $row->dispute_note, $row->resolution_note])->filter()->implode(' — ') ?: null,
                'disputed_amount' => $row->disputed_amount !== null ? round((float) $row->disputed_amount, 2) : null,
            ])
            ->all();
    }
}

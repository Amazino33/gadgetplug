<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\CashSubmission;
use App\Models\Store;
use App\Models\TillExpense;
use App\Services\Cash\CashDrawer;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Section D: cash per Lagos day — what the tills should have handed over, what
 * was recorded as handed over, what was confirmed, and the running balance
 * still owed.
 *
 * Expected cash is CashDrawer::takingsIn() (cash sales less change, cash legs of
 * split sales, debt repaid in cash at the till, less cash refunds) less till
 * expenses — exactly the settlement's definition, a day at a time.
 *
 * The balance starts from what was still owed when the period began (all cash
 * ever expected before it, less everything confirmed before it), because a
 * handover on 2 November is often October's takings.
 *
 * "Confirmed" counts a confirmed handover in full and a settled dispute at what
 * was agreed to have arrived — CashSubmission::EFFECTIVE_AMOUNT_SQL without the
 * pending ones. A handover still waiting for its receiver is recorded but not
 * yet confirmed; one in dispute is recorded and counts for nothing until settled.
 *
 * Handovers are filed by when the cash changed hands (handed_at), so one copied
 * in from the paper cash book lands on the book's day. Each day shows three
 * figures side by side — what the system expected, what the book says (handovers
 * copied from it), and what was confirmed — and is flagged when they disagree.
 * The book was copied blind: nobody saw the expected figure while typing it.
 */
final class StatementCashDays
{
    /**
     * @return array{brought_forward: float, days: list<array<string, mixed>>, totals: array<string, float>, carried_forward: float}
     */
    public function for(Store $store, StatementPeriod $period): array
    {
        $broughtForward = $this->owedBefore($store, $period->from);
        $running = $broughtForward;
        $days = [];

        foreach ($period->days() as $date) {
            [$start, $end] = StatementPeriod::dayBounds($date);

            $takings = CashDrawer::takingsIn($store->vendor_id, $store->id, null, $start, $end);
            $spent = $this->tillExpenses($store, $start, $end);
            $expected = round($takings - $spent, 2);

            $submissions = CashSubmission::query()
                ->where('store_id', $store->id)
                ->handedBetween($start, $end)
                ->get();

            $recorded = round((float) $submissions->sum('amount'), 2);
            $confirmed = $this->confirmed($submissions);
            $book = $submissions->filter(fn (CashSubmission $s) => $s->isBackfill());
            $bookPending = $book->where('status', CashSubmission::STATUS_PENDING);

            $running = round($running + $expected - $confirmed, 2);

            // Where the three figures part. Normal on a day the cash was kept
            // overnight and handed over the next morning; the running balance
            // says whether it caught up.
            $disagree = [];

            if (abs($expected - $recorded) >= 0.01) {
                $disagree[] = 'expected_vs_recorded';
            }

            if (abs($recorded - $confirmed) >= 0.01) {
                $disagree[] = 'recorded_vs_confirmed';
            }

            $days[] = [
                'date' => $date,
                'weekday' => CarbonImmutable::parse($date)->format('D'),
                'takings' => round($takings, 2),
                'till_expenses' => $spent,
                'expected' => $expected,
                'recorded' => $recorded,
                'confirmed' => $confirmed,
                'pending' => round((float) $submissions->where('status', CashSubmission::STATUS_PENDING)->sum('amount'), 2),
                'disputed' => round((float) $submissions->where('status', CashSubmission::STATUS_DISPUTED)->sum('amount'), 2),
                'handovers' => $submissions->count(),
                // From the paper cash book: all of it, and what still waits
                // for the owner to confirm.
                'book' => round((float) $book->sum('amount'), 2),
                'book_handovers' => $book->count(),
                'book_pending' => round((float) $bookPending->sum('amount'), 2),
                'book_pending_handovers' => $bookPending->count(),
                'live_handovers' => $submissions->count() - $book->count(),
                'difference' => round($expected - $recorded, 2),
                'disagrees' => $disagree,
                'owed_running' => $running,
            ];
        }

        $totals = [];

        foreach (['takings', 'till_expenses', 'expected', 'recorded', 'confirmed', 'pending', 'disputed', 'book', 'book_pending'] as $key) {
            $totals[$key] = round((float) array_sum(array_column($days, $key)), 2);
        }

        $totals['book_handovers'] = array_sum(array_column($days, 'book_handovers'));
        $totals['book_pending_handovers'] = array_sum(array_column($days, 'book_pending_handovers'));
        $totals['days_disagreeing'] = count(array_filter($days, fn (array $day) => $day['disagrees'] !== []));

        return [
            'brought_forward' => $broughtForward,
            'days' => $days,
            'totals' => $totals,
            'carried_forward' => $running,
        ];
    }

    /** Cash expected back before the period began, less what was confirmed before it. */
    private function owedBefore(Store $store, CarbonInterface $from): float
    {
        $before = CarbonImmutable::instance($from)->subSecond();

        $takings = CashDrawer::takingsIn($store->vendor_id, $store->id, null, CarbonImmutable::create(2000), $before);
        $spent = $this->tillExpenses($store, CarbonImmutable::create(2000), $before);

        $confirmed = $this->confirmed(CashSubmission::query()
            ->where('store_id', $store->id)
            ->where('handed_at', '<', $from)
            ->get());

        return round($takings - $spent - $confirmed, 2);
    }

    private function tillExpenses(Store $store, CarbonInterface $start, CarbonInterface $end): float
    {
        return round((float) TillExpense::query()->forStore($store->id)->spentBetween($start, $end)->sum('amount'), 2);
    }

    /** @param  \Illuminate\Support\Collection<int, CashSubmission>  $submissions */
    private function confirmed($submissions): float
    {
        return round((float) $submissions->sum(fn (CashSubmission $s) => match (true) {
            $s->status === CashSubmission::STATUS_CONFIRMED => (float) $s->amount,
            $s->status === CashSubmission::STATUS_RESOLVED && $s->resolution_outcome === CashSubmission::OUTCOME_ACCEPTED => (float) $s->amount,
            $s->status === CashSubmission::STATUS_RESOLVED => (float) ($s->disputed_amount ?? 0),
            default => 0.0,
        }), 2);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\Expense;
use App\Models\Store;
use App\Models\TillExpense;
use App\Support\Pos\BusinessDate;

/**
 * Section F: money spent for this branch in the period.
 *
 * Two sources, kept apart because they are different money (see the Checkmate
 * notes): till expenses came out of the cash drawer before it was handed over
 * and already reduce expected cash; other expenses were paid from the
 * business's accounts. Listed, never summed into one figure without the split.
 */
final class StatementExpenses
{
    /**
     * @return array{till: list<array<string, mixed>>, other: list<array<string, mixed>>, till_total: float, other_total: float}
     */
    public function for(Store $store, StatementPeriod $period): array
    {
        $till = TillExpense::query()
            ->forStore($store->id)
            ->spentBetween($period->from, $period->to)
            ->with('loggedBy:id,name')
            ->orderBy('spent_at')
            ->get()
            ->map(fn (TillExpense $expense) => [
                'date' => BusinessDate::of($expense->spent_at),
                'amount' => round((float) $expense->amount, 2),
                'reason' => $expense->reason,
                'by' => $expense->loggedBy?->name,
            ])
            ->all();

        $other = Expense::query()
            ->where('store_id', $store->id)
            ->whereDate('incurred_at', '>=', $period->fromDate)
            ->whereDate('incurred_at', '<=', $period->toDate)
            ->orderBy('incurred_at')
            ->get()
            ->map(fn (Expense $expense) => [
                'date' => $expense->incurred_at?->toDateString(),
                'amount' => round((float) $expense->amount, 2),
                'category' => $expense->category,
                'description' => $expense->description,
            ])
            ->all();

        return [
            'till' => $till,
            'other' => $other,
            'till_total' => round(array_sum(array_column($till, 'amount')), 2),
            'other_total' => round(array_sum(array_column($other, 'amount')), 2),
        ];
    }
}

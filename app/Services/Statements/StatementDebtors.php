<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\DebtToReview;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\Store;
use App\Services\Pos\CustomerDebtService;
use App\Support\Pos\BusinessDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Section E: who owes this branch money at the end of the period, how old it
 * is, and what moved on credit during the period.
 *
 * Balances and aging are CustomerDebtService::ageing() as of the period end
 * (payments clear the oldest charge first). Movements in the period are the
 * ledger rows stamped with this branch, by their trading day (occurred_at):
 * new credit, money repaid, and write-offs split into voided sales and real
 * bad debt.
 *
 * A credit sale nobody is named for yet is on no customer's ledger, but the
 * branch is owed it all the same: each is a row of its own, in the totals too.
 */
final class StatementDebtors
{
    public function __construct(private readonly CustomerDebtService $debts) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Store $store, StatementPeriod $period): array
    {
        $ageing = $this->debts->ageing($store->vendor_id, $store->id, $period->to);

        // Deleted since, perhaps, but they are still who owed it.
        $customers = PosCustomer::withTrashed()
            ->whereIn('id', $ageing['debtors']->pluck('customer_id'))
            ->get(['id', 'name', 'phone'])
            ->keyBy('id');

        $debtors = $ageing['debtors']
            ->map(fn (array $debtor) => $debtor + [
                'name' => $customers->get($debtor['customer_id'])?->name ?? 'Unknown customer',
                'phone' => $customers->get($debtor['customer_id'])?->phone,
            ])
            ->values();

        $unnamed = $this->unnamed($store, $period);
        $buckets = $ageing['buckets'];

        foreach ($unnamed as $row) {
            $buckets[$row['bucket']] = round($buckets[$row['bucket']] + $row['outstanding'], 2);
        }

        $unnamedInPeriod = $unnamed->where('oldest_unpaid_at', '>=', $period->fromDate);

        $inPeriod = fn () => PosCustomerLedgerEntry::query()
            ->forVendor($store->vendor_id)
            ->where('store_id', $store->id)
            ->whereBetween('occurred_at', [$period->fromDate, $period->toDate]);

        return [
            'as_of' => $period->toDate,
            'total_outstanding' => round($ageing['total'] + $unnamed->sum('outstanding'), 2),
            'buckets' => $buckets,
            'debtors' => $debtors->concat($unnamed)->sortByDesc('outstanding')->values()->all(),
            'movement' => [
                'new_credit' => round((float) $inPeriod()->charges()->sum('amount') + $unnamedInPeriod->sum('outstanding'), 2),
                'repaid' => round(abs((float) $inPeriod()->where('direction', PosCustomerLedgerEntry::DIRECTION_PAYMENT)->sum('amount')), 2),
                'written_off_voided_sale' => round(abs((float) $inPeriod()->voidedSaleWriteOffs()->sum('amount')), 2),
                'written_off_bad_debt' => round(abs((float) $inPeriod()->badDebtWriteOffs()->sum('amount')), 2),
            ],
        ];
    }

    /**
     * Debts still waiting for a manager to say who owes them, as debtor rows.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function unnamed(Store $store, StatementPeriod $period): Collection
    {
        return DebtToReview::query()
            ->where('store_id', $store->id)
            ->open()
            ->with('sale')
            ->get()
            ->map(function (DebtToReview $debt) use ($period) {
                $day = BusinessDate::of($debt->sale->completed_at ?? $debt->sale->created_at);
                $days = (int) Carbon::parse($day)->diffInDays(Carbon::parse($period->toDate));

                return [
                    'customer_id' => null,
                    'name' => "No customer named ({$debt->sale->reference})",
                    'phone' => $debt->sent_phone,
                    'outstanding' => $debt->owed(),
                    'oldest_unpaid_at' => $day,
                    'days_oldest' => $days,
                    'bucket' => match (true) {
                        $days <= 30 => '0_30',
                        $days <= 60 => '31_60',
                        $days <= 90 => '61_90',
                        default => 'over_90',
                    },
                    'last_payment_at' => null,
                ];
            })
            ->filter(fn (array $row) => $row['oldest_unpaid_at'] <= $period->toDate && $row['outstanding'] > 0.009)
            ->values();
    }
}

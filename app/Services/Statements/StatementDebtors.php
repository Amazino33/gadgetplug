<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\Store;
use App\Services\Pos\CustomerDebtService;

/**
 * Section E: who owes this branch money at the end of the period, how old it
 * is, and what moved on credit during the period.
 *
 * Balances and aging are CustomerDebtService::ageing() as of the period end
 * (payments clear the oldest charge first). Movements in the period are the
 * ledger rows stamped with this branch, by their trading day (occurred_at):
 * new credit, money repaid, and write-offs split into voided sales and real
 * bad debt.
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

        $customers = PosCustomer::query()
            ->whereIn('id', $ageing['debtors']->pluck('customer_id'))
            ->get(['id', 'name', 'phone'])
            ->keyBy('id');

        $debtors = $ageing['debtors']
            ->map(fn (array $debtor) => $debtor + [
                'name' => $customers->get($debtor['customer_id'])?->name ?? 'Unknown customer',
                'phone' => $customers->get($debtor['customer_id'])?->phone,
            ])
            ->values()
            ->all();

        $inPeriod = fn () => PosCustomerLedgerEntry::query()
            ->forVendor($store->vendor_id)
            ->where('store_id', $store->id)
            ->whereBetween('occurred_at', [$period->fromDate, $period->toDate]);

        return [
            'as_of' => $period->toDate,
            'total_outstanding' => $ageing['total'],
            'buckets' => $ageing['buckets'],
            'debtors' => $debtors,
            'movement' => [
                'new_credit' => round((float) $inPeriod()->charges()->sum('amount'), 2),
                'repaid' => round(abs((float) $inPeriod()->where('direction', PosCustomerLedgerEntry::DIRECTION_PAYMENT)->sum('amount')), 2),
                'written_off_voided_sale' => round(abs((float) $inPeriod()->voidedSaleWriteOffs()->sum('amount')), 2),
                'written_off_bad_debt' => round(abs((float) $inPeriod()->badDebtWriteOffs()->sum('amount')), 2),
            ],
        ];
    }
}

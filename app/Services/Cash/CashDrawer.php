<?php

declare(strict_types=1);

namespace App\Services\Cash;

use App\Models\CashSubmission;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosDebtPayment;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSalePayment;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How much cash a person should be holding, and what they have handed over.
 *
 * Nothing is stored. The figure is always taken in minus handed over, derived
 * from the sales themselves, so it cannot drift from the takings that produced
 * it — the same rule the picking ledger follows.
 *
 * Deliberately a running balance per person and branch rather than per session.
 * A storekeeper hands cash over when the owner turns up, not when a shift ends,
 * and tying the figure to sessions would leave money unaccounted for between
 * them. Session close still does its own count for the Z-report; the two answer
 * different questions and neither replaces the other.
 *
 * The opening float is not counted. This is money the till has TAKEN, not
 * everything in the drawer — the float belongs to the shop and goes back at
 * close, so counting it would ask a cashier to hand over money that was never
 * theirs to hand.
 */
class CashDrawer
{
    /**
     * Cash this person has taken at this branch and not yet handed over.
     */
    public static function expectedFrom(int $vendorId, int $storeId, int $userId): float
    {
        return round(
            self::takings($vendorId, $storeId, $userId) - self::submitted($vendorId, $storeId, $userId),
            2,
        );
    }

    /**
     * Every naira of cash that has passed into this person's hands here.
     *
     * Cash sales are measured as tendered minus change, which is what actually
     * stayed in the drawer — the sale total would overstate it on every sale
     * where change was given.
     */
    public static function takings(int $vendorId, int $storeId, int $userId): float
    {
        return self::takingsIn($vendorId, $storeId, userId: $userId);
    }

    /**
     * The same figure, over a window and optionally across everyone at the branch.
     *
     * Kept as one definition rather than two. What counts as cash in the drawer
     * has three fiddly rules in it — tendered minus change rather than the sale
     * total, the cash leg of a split, refunds paid back out — and a settlement
     * statement that recalculated them separately would drift from the figure
     * the cashier is actually asked to hand over.
     *
     * @param  int|null  $userId  Null for every cashier at the branch.
     * @param  \DateTimeInterface|null  $from  Null for all time.
     */
    public static function takingsIn(
        int $vendorId,
        int $storeId,
        ?int $userId = null,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
    ): float {
        $cashSales = (float) PosSale::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $storeId)
            ->when($userId, fn ($q) => $q->where('cashier_id', $userId))
            ->when($from, fn ($q) => $q->whereBetween('completed_at', [$from, $to]))
            ->where('status', '!=', 'voided')
            ->where('payment_method', 'cash')
            ->selectRaw('COALESCE(SUM(amount_tendered - change_given), 0) as cash')
            ->value('cash');

        // A split sale's cash legs are real cash in the drawer even though the
        // sale itself is not a cash sale. Change on a split is always given in
        // cash, so it comes off — once per sale, not once per cash leg. Joining
        // the payments and subtracting change on every cash row took it off
        // twice when a sale had two cash legs; CashUpExpectation has always
        // done it this way, and the two must agree.
        $splitSales = fn () => PosSale::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $storeId)
            ->when($userId, fn ($query) => $query->where('cashier_id', $userId))
            ->when($from, fn ($query) => $query->whereBetween('completed_at', [$from, $to]))
            ->where('status', '!=', 'voided')
            ->where('payment_method', 'split');

        $splitCashLegs = (float) PosSalePayment::query()
            ->whereIn('pos_sale_id', $splitSales()->select('id'))
            ->where('method', 'cash')
            ->sum('amount');

        $splitChange = (float) $splitSales()->sum('change_given');

        $splitCash = $splitCashLegs - $splitChange;

        // Debt a customer paid down in cash at this till. The money went into
        // the same drawer as the takings, so it is expected back the same way —
        // CashUpExpectation already counts it, and the settlement must too.
        // Only till repayments (pos_debt_payments, which record the method and
        // who took it); a repayment recorded on the Customer Debts screen never
        // touched a till and is reported apart (repaidOutsideTill()).
        $debtRepaid = self::tillDebtRepaymentsIn($vendorId, $storeId, $userId, $from, $to);

        // Money handed back out of the same drawer. Dated by when it was handed
        // back, not when the original sale was rung — a refund paid this month
        // for last month's sale leaves this month's drawer.
        $refunds = (float) PosReturn::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_returns.original_sale_id')
            ->where('pos_returns.vendor_id', $vendorId)
            ->when($userId, fn ($q) => $q->where('pos_returns.cashier_id', $userId))
            ->where('pos_sales.store_id', $storeId)
            ->when($from, fn ($q) => $q->whereBetween('pos_returns.created_at', [$from, $to]))
            ->where('pos_returns.refund_method', 'cash')
            ->sum('pos_returns.refund_amount');

        return round($cashSales + $splitCash + $debtRepaid - $refunds, 2);
    }

    /**
     * Debt repaid in cash at a till, over a window.
     *
     * pos_debt_payments.collected_at is the Lagos trading day the money came in
     * (a date, not a time), so the window's bounds are turned into Lagos days
     * through BusinessDate rather than compared as timestamps.
     */
    public static function tillDebtRepaymentsIn(
        int $vendorId,
        int $storeId,
        ?int $userId = null,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
    ): float {
        return round((float) PosDebtPayment::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $storeId)
            ->where('method', 'cash')
            ->when($userId, fn ($query) => $query->where('collected_by', $userId))
            ->when($from, fn ($query) => $query->where('collected_at', '>=', BusinessDate::of(CarbonImmutable::instance($from))))
            ->when($to, fn ($query) => $query->where('collected_at', '<=', BusinessDate::of(CarbonImmutable::instance($to))))
            ->sum('amount'), 2);
    }

    /** Who took cash debt repayments at this till, over the same window. */
    private static function tillDebtCollectors(
        int $vendorId,
        int $storeId,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
    ): Collection {
        return PosDebtPayment::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $storeId)
            ->where('method', 'cash')
            ->when($from, fn ($query) => $query->where('collected_at', '>=', BusinessDate::of(CarbonImmutable::instance($from))))
            ->when($to, fn ($query) => $query->where('collected_at', '<=', BusinessDate::of(CarbonImmutable::instance($to))))
            ->distinct()
            ->pluck('collected_by');
    }

    /**
     * Cash debt repayments recorded OUTSIDE a till — on the Customer Debts
     * screen, or settled at a cash-up review — per person who recorded them.
     *
     * Deliberately not part of takingsIn(): the cash-up does not expect this
     * money back from any drawer, and the settlement must not either. But the
     * money is real and somebody is holding it, so it is reported here rather
     * than left to disappear between the two.
     *
     * "Cash" means the repayment was posted to one of the vendor's cash
     * accounts (the screen asks "cash to the till, or directly to the bank?").
     * The person is pos_customer_ledger_entries.created_by — the signed-in user
     * who recorded it, never a typed name.
     *
     * @return Collection<int, array{user_id: ?int, name: string, amount: float, entries: int, source: string}>
     */
    public static function repaidOutsideTill(
        int $vendorId,
        int $storeId,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
    ): Collection {
        $entryClass = (new PosCustomerLedgerEntry)->getMorphClass();

        $rows = PosCustomerLedgerEntry::query()
            ->from('pos_customer_ledger_entries as e')
            ->join('financial_ledger_entries as f', function ($join) use ($entryClass) {
                $join->on('f.source_id', '=', 'e.id')
                    ->where('f.source_type', '=', $entryClass)
                    ->where('f.direction', '=', 'in');
            })
            ->join('financial_accounts as a', 'a.id', '=', 'f.financial_account_id')
            ->where('e.vendor_id', $vendorId)
            ->where('e.store_id', $storeId)
            ->where('e.direction', PosCustomerLedgerEntry::DIRECTION_PAYMENT)
            ->where('a.type', 'cash')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('pos_debt_payments as p')
                ->whereColumn('p.pos_customer_ledger_entry_id', 'e.id'))
            ->when($from, fn ($query) => $query->where('e.occurred_at', '>=', BusinessDate::of(CarbonImmutable::instance($from))))
            ->when($to, fn ($query) => $query->where('e.occurred_at', '<=', BusinessDate::of(CarbonImmutable::instance($to))))
            ->get(['e.created_by', 'e.amount', 'e.description']);

        if ($rows->isEmpty()) {
            return collect();
        }

        $names = DB::table('users')->whereIn('id', $rows->pluck('created_by')->filter())->pluck('name', 'id');

        return $rows
            // A cash-up correction is a credit sale found paid in the drawer at
            // review; it is still outside takingsIn(), but it is a different
            // story from money handed to someone at the office, so it is kept
            // apart. RecordRectificationAction writes exactly this suffix.
            ->groupBy(fn ($row) => ($row->created_by ?? 0).'|'.(str_ends_with((string) $row->description, 'corrected at cash-up') ? 'cash_up_correction' : 'customer_debts_screen'))
            ->map(function (Collection $group) use ($names) {
                $first = $group->first();
                $userId = $first->created_by !== null ? (int) $first->created_by : null;

                return [
                    'user_id' => $userId,
                    'name' => $userId !== null ? ($names[$userId] ?? 'Unknown') : 'Unknown',
                    // Stored negative (a payment reduces what is owed); reported positive.
                    'amount' => round(abs((float) $group->sum('amount')), 2),
                    'entries' => $group->count(),
                    'source' => str_ends_with((string) $first->description, 'corrected at cash-up') ? 'cash_up_correction' : 'customer_debts_screen',
                ];
            })
            ->sortByDesc('amount')
            ->values();
    }

    /** What this person has already handed over here, disputes excluded. */
    public static function submitted(int $vendorId, int $storeId, int $userId): float
    {
        // Summed on the effective amount, not the claimed one: a dispute
        // settled against the submitter only credits them with what both
        // parties agreed actually arrived.
        return round((float) CashSubmission::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $storeId)
            ->where('submitted_by', $userId)
            ->againstBalance()
            ->selectRaw('COALESCE(SUM('.CashSubmission::EFFECTIVE_AMOUNT_SQL.'), 0) as handed')
            ->value('handed'), 2);
    }

    /**
     * Who collected what at a branch over a window, and what they handed over.
     *
     * The names matter more than the total: "the branch is short ₦40,000" is not
     * something anybody can act on, while "Chioma collected ₦40,000 and has
     * handed over none of it" is a conversation with a specific person.
     *
     * One takingsIn() call per cashier rather than one grouped query. The cash
     * rules are fiddly enough — tendered minus change, split legs, refunds —
     * that having a second, grouped copy of them is how the branch total and the
     * per-person figures end up disagreeing with each other.
     *
     * @return Collection<int, array{user_id: int, name: string, collected: float, handed_over: float, outstanding: float}>
     */
    public static function cashiersAt(
        int $vendorId,
        int $storeId,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
    ): Collection {
        $cashierIds = PosSale::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $storeId)
            ->where('status', '!=', 'voided')
            ->when($from, fn ($q) => $q->whereBetween('completed_at', [$from, $to]))
            ->distinct()
            ->pluck('cashier_id')
            // Somebody who only took debt repayments in cash rang no sale, but
            // is still holding drawer money takingsIn() expects back.
            ->merge(self::tillDebtCollectors($vendorId, $storeId, $from, $to))
            ->filter()
            ->unique()
            ->values();

        if ($cashierIds->isEmpty()) {
            return collect();
        }

        $names = DB::table('users')->whereIn('id', $cashierIds)->pluck('name', 'id');

        return $cashierIds
            ->map(function ($userId) use ($vendorId, $storeId, $from, $to, $names) {
                $userId = (int) $userId;

                $collected = self::takingsIn($vendorId, $storeId, $userId, $from, $to);

                $handedOver = round((float) CashSubmission::query()
                    ->where('store_id', $storeId)
                    ->where('submitted_by', $userId)
                    // When the cash changed hands, so a handover copied in
                    // from the book lands on the day the book says.
                    ->when($from, fn ($q) => $q->whereBetween('handed_at', [$from, $to]))
                    ->againstBalance()
                    ->selectRaw('COALESCE(SUM('.CashSubmission::EFFECTIVE_AMOUNT_SQL.'), 0) as handed')
                    ->value('handed'), 2);

                return [
                    'user_id' => $userId,
                    'name' => $names[$userId] ?? 'Unknown',
                    'collected' => $collected,
                    'handed_over' => $handedOver,
                    'outstanding' => round($collected - $handedOver, 2),
                ];
            })
            // Somebody who took nothing in the window is not part of this
            // conversation, even though they rang a refund or a card sale.
            ->filter(fn (array $row) => abs($row['collected']) > 0.009 || abs($row['handed_over']) > 0.009)
            ->sortByDesc('outstanding')
            ->values();
    }

    /**
     * Everyone holding cash at a branch, biggest first.
     *
     * The owner's view of where the money is — one row per person still
     * carrying takings they have not handed over.
     *
     * @return Collection<int, array{user_id: int, name: string, expected: float}>
     */
    public static function holdingsAt(int $vendorId, int $storeId): Collection
    {
        $cashiers = PosSale::query()
            ->where('vendor_id', $vendorId)
            ->where('store_id', $storeId)
            ->where('status', '!=', 'voided')
            ->distinct()
            ->pluck('cashier_id')
            ->merge(self::tillDebtCollectors($vendorId, $storeId))
            ->filter()
            ->unique()
            ->values();

        return $cashiers
            ->map(fn ($userId) => [
                'user_id' => (int) $userId,
                'name' => DB::table('users')->where('id', $userId)->value('name') ?? 'Unknown',
                'expected' => self::expectedFrom($vendorId, $storeId, (int) $userId),
            ])
            ->filter(fn (array $row) => $row['expected'] > 0.009)
            ->sortByDesc('expected')
            ->values();
    }
}

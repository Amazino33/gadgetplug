<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\AuditSession;
use App\Models\CashSubmission;
use App\Models\StockTakeResult;
use App\Models\Store;
use App\Services\Cash\StoreReconciliation;
use App\Services\Reporting\SalesReportService;
use App\Support\Pos\BusinessDate;

/**
 * The monthly store statement, as a live draft.
 *
 * Built on the settlement (StoreReconciliation::forStore) for profit, cash and
 * the outstanding buckets, so the statement and the Store Settlement page can
 * never disagree about the same money; the other sections read the ledgers
 * they own. Everything is computed here, nothing is stored: a finalised
 * statement freezes this payload whole.
 *
 * The payload is plain arrays of scalars so it can be frozen as JSON whole.
 */
final class MonthlyStatementBuilder
{
    /**
     * 2: book_lines, final_balance and provisional added (Phase 4).
     * 3: record repairs apart from counts (red_flags.record_repairs,
     *    final_balance.goods.accounted.record_repairs). Copies frozen at 2
     *    lack them; the views print them without.
     * 4: counts approved by the person who counted them
     *    (red_flags.own_count_approvals, Phase 5b); data health names products
     *    an approved count confirmed (health unexplained_stock.confirmed).
     */
    public const VERSION = 4;

    public function __construct(
        private readonly StoreReconciliation $reconciliation,
        private readonly SalesReportService $sales,
        private readonly StatementStock $stock,
        private readonly StatementSalesDays $salesDays,
        private readonly StatementCashDays $cashDays,
        private readonly StatementDebtors $debtors,
        private readonly StatementExpenses $expenses,
        private readonly StatementRedFlags $redFlags,
        private readonly StatementHealthChecks $health,
        private readonly StatementBookLines $bookLines,
        private readonly StatementGoodsBalance $goods,
    ) {}

    /** @return array<string, mixed> */
    public function build(Store $store, StatementPeriod $period): array
    {
        $store->loadMissing('vendor:id,name');

        $settlement = $this->reconciliation->forStore($store, $period->from, $period->to);
        $salesSummary = $this->sales->summary($store->vendor_id, $period->from, $period->to, $store->id);

        $stock = $this->stock->for($store, $period);
        $salesDays = $this->salesDays->for($store, $period);
        $cashDays = $this->cashDays->for($store, $period);
        $debtors = $this->debtors->for($store, $period);
        $expenses = $this->expenses->for($store, $period);
        $redFlags = $this->redFlags->for($store, $period);
        $health = $this->health->all($store, $period, $stock, $cashDays);
        $counts = $this->unapprovedCounts($store);

        $cash = $settlement['cash'];
        $outstanding = $settlement['outstanding'];
        $grossProfit = (float) $settlement['profit']['profit'];

        $statement = [
            'version' => self::VERSION,
            'meta' => [
                'vendor' => ['id' => $store->vendor_id, 'name' => $store->vendor?->name],
                'store' => ['id' => $store->id, 'name' => $store->name],
                'period' => [
                    'type' => $period->type,
                    'label' => $period->label(),
                    'from_date' => $period->fromDate,
                    'to_date' => $period->toDate,
                    'from_utc' => $period->from->toDateTimeString(),
                    'to_utc' => $period->to->toDateTimeString(),
                    'timezone' => BusinessDate::timezone(),
                ],
                'generated_at' => now()->toDateTimeString(),
                // A period still running will move; the draft says so.
                'period_complete' => $period->isComplete(),
            ],

            // ── A. Summary ───────────────────────────────────────────────
            'summary' => [
                'sales' => [
                    'revenue' => round((float) $salesSummary['revenue'], 2),
                    'shop_revenue' => round((float) $salesSummary['pos_revenue'], 2),
                    'online_revenue' => round((float) $salesSummary['online_revenue'], 2),
                    'shop_sales' => $salesDays['totals']['sales'],
                    'shop_takings' => $salesDays['totals']['total'],
                    'refunds' => round((float) $salesSummary['refunds'], 2),
                ],
                'profit' => [
                    'revenue' => (float) $settlement['profit']['revenue'],
                    'cogs' => (float) $settlement['profit']['cogs'],
                    'gross_profit' => $grossProfit,
                    'till_expenses' => (float) $cash['till_expenses'],
                    'net' => round($grossProfit - (float) $cash['till_expenses'], 2),
                    'other_expenses' => $expenses['other_total'],
                    // Honest labelling: revenue whose cost is unknown is left
                    // out of profit; estimated costs make it approximate.
                    'no_cost_revenue' => round((float) $salesSummary['no_cost_revenue'], 2),
                    'cost_is_estimated' => (bool) $salesSummary['cost_is_estimated'],
                ],
                'cash' => [
                    'takings' => (float) $cash['takings'],
                    'till_debt_repayments' => (float) ($cash['till_debt_repayments'] ?? 0),
                    'till_expenses' => (float) $cash['till_expenses'],
                    'expected' => (float) $cash['expected'],
                    'recorded' => (float) $cash['submitted_total'],
                    'confirmed' => (float) $cash['confirmed'],
                    'not_submitted' => (float) $outstanding['unsubmitted'],
                    'pending_confirmation' => (float) $outstanding['pending_confirmation'],
                    'disputed' => (float) $outstanding['disputed'],
                    'true_shortage' => (float) $outstanding['true_shortage'],
                    'overage' => (float) $outstanding['overage'],
                    // Cash repaid on debts outside a till: not in expected cash,
                    // but somebody is holding it. One row per person.
                    'repaid_outside_till_total' => (float) ($cash['repaid_outside_till_total'] ?? 0),
                    'repaid_outside_till' => $cash['repaid_outside_till'] ?? [],
                    'brought_forward' => $cashDays['brought_forward'],
                    'carried_forward' => $cashDays['carried_forward'],
                    'by_person' => array_values($settlement['cashiers']),
                    // Days where expected, recorded and confirmed part.
                    'days_disagreeing' => $cashDays['totals']['days_disagreeing'],
                    // Handovers copied in from the paper cash book. Until the
                    // owner has answered every one, the cash figures are
                    // provisional (Phase 4 watermark).
                    'book' => $this->bookEntries($store, $period),
                ],
                'debt' => [
                    'new_credit' => $debtors['movement']['new_credit'],
                    'repaid' => $debtors['movement']['repaid'],
                    'written_off_voided_sale' => $debtors['movement']['written_off_voided_sale'],
                    'written_off_bad_debt' => $debtors['movement']['written_off_bad_debt'],
                    'outstanding' => $debtors['total_outstanding'],
                ],
                'stock' => [
                    'closing_value' => $stock['totals']['closing_value'],
                    'value_basis' => $stock['value_basis'],
                    'closing_units' => $stock['totals']['closing_on_shelf'],
                    'negative_closing_products' => $stock['totals']['negative_closing'],
                    'uncosted_products' => $stock['totals']['uncosted_products'],
                ],
                'counts' => $counts,
                'flags' => array_map(fn (array $flag) => [
                    'count' => $flag['count'],
                    'total' => $flag['total'] ?? null,
                ], $redFlags),
                'health' => [
                    'problems' => count(array_filter($health, fn ($check) => $check['severity'] === 'problem')),
                    'warnings' => count(array_filter($health, fn ($check) => $check['severity'] === 'warning')),
                ],
            ],

            // The top of page 1: goods and money, what is left to explain.
            'final_balance' => $this->finalBalance(
                $this->goods->for($store, $period),
                $cash,
                $outstanding,
                $grossProfit,
                (float) $cash['till_expenses'] + (float) $expenses['other_total'],
                (float) $debtors['total_outstanding'],
            ),

            'stock' => $stock,                 // B
            'sales_days' => $salesDays,        // C
            'cash_days' => $cashDays,          // D
            'book_lines' => $this->bookLines->for($store, $period), // D, line by line
            'debtors' => $debtors,             // E
            'expenses' => $expenses,           // F
            'red_flags' => $redFlags,          // G
            'health' => $health,               // H
        ];

        // Read from the statement itself, so a frozen copy keeps the reasons
        // that stood when it was finalised.
        $statement['provisional'] = StatementProvisional::assess($statement);

        return $statement;
    }

    /**
     * Goods and money side by side.
     *
     *   cash short       = expected cash (after till expenses) − confirmed handed over
     *   total to explain = cash short + missing goods
     *   profit after missing goods = gross profit − expenses − missing goods
     *
     * Customer debt is shown apart: owed, not missing. While missing goods are
     * unknown (nothing counted), the totals that need them are unknown too.
     *
     * @param  array<string, mixed>  $goods  StatementGoodsBalance::for()
     * @param  array<string, mixed>  $cash  the settlement's cash figures
     * @param  array<string, mixed>  $outstanding  the settlement's outstanding buckets
     * @return array<string, mixed>
     */
    private function finalBalance(array $goods, array $cash, array $outstanding, float $grossProfit, float $expenses, float $owed): array
    {
        $expected = (float) $cash['expected'];
        $confirmed = (float) $cash['confirmed'];
        $short = round($expected - $confirmed, 2);
        $missing = $goods['missing'];

        return [
            'goods' => $goods,
            'money' => [
                'expected' => $expected,
                'confirmed' => $confirmed,
                // Positive: short. Negative: more confirmed than expected.
                'short' => $short,
                // How the shortage splits: never handed over or disputed (the
                // settlement's unexplained shortage), and recorded as handed
                // over but not confirmed yet.
                'unexplained' => (float) $outstanding['true_shortage'],
                'not_yet_confirmed' => round(max(0, $short - (float) $outstanding['true_shortage']), 2),
            ],
            'total_to_explain' => $missing === null ? null : round($short + $missing, 2),
            'profit' => [
                'gross_profit' => round($grossProfit, 2),
                'expenses' => round($expenses, 2),
                'missing_goods' => $missing,
                'after_missing' => $missing === null ? null : round($grossProfit - $expenses - $missing, 2),
                'before_missing' => round($grossProfit - $expenses, 2),
            ],
            'owed_by_customers' => round($owed, 2),
        ];
    }

    /**
     * Handovers in the period copied from the paper cash book, by where they
     * stand with the owner.
     *
     * @return array{entries: int, total: float, pending: int, pending_amount: float, confirmed: int, disputed: int, fully_confirmed: bool}
     */
    private function bookEntries(Store $store, StatementPeriod $period): array
    {
        $rows = CashSubmission::query()
            ->where('store_id', $store->id)
            ->backfilled()
            ->handedBetween($period->from, $period->to)
            ->get(['status', 'amount']);

        $pending = $rows->where('status', CashSubmission::STATUS_PENDING);

        return [
            'entries' => $rows->count(),
            'total' => round((float) $rows->sum('amount'), 2),
            'pending' => $pending->count(),
            'pending_amount' => round((float) $pending->sum('amount'), 2),
            'confirmed' => $rows->whereIn('status', [CashSubmission::STATUS_CONFIRMED, CashSubmission::STATUS_RESOLVED])->count(),
            'disputed' => $rows->where('status', CashSubmission::STATUS_DISPUTED)->count(),
            'fully_confirmed' => $pending->isEmpty() && $rows->where('status', CashSubmission::STATUS_DISPUTED)->isEmpty(),
        ];
    }

    /**
     * Count differences still waiting for a decision at this branch: Stock Take
     * results not yet approved or rejected, and old Inventory Count lines left
     * in discrepancy. Until decided, the shelf and the books disagree.
     *
     * @return array{stock_take_pending: int, stock_take_pending_value: float, legacy_discrepancies: int}
     */
    private function unapprovedCounts(Store $store): array
    {
        $pending = StockTakeResult::query()
            ->where('store_id', $store->id)
            ->where('status', StockTakeResult::STATUS_PENDING)
            ->where('variance_qty', '!=', 0);

        $legacy = AuditSession::query()
            ->where('vendor_id', $store->vendor_id)
            ->where('status', 'discrepancy')
            ->with(['countSession:id,store_id', 'stockTakeTask:id,store_id', 'product:id,store_id'])
            ->get()
            ->filter(fn (AuditSession $line) => (int) ($line->stockTakeTask?->store_id ?? $line->countSession?->store_id ?? $line->product?->store_id) === (int) $store->id)
            ->count();

        return [
            'stock_take_pending' => (clone $pending)->count(),
            'stock_take_pending_value' => round(abs((float) (clone $pending)->sum('variance_value')), 2),
            'legacy_discrepancies' => $legacy,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\InventoryLedger;
use App\Models\Picking;
use App\Models\PickingLedgerEntry;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSaleReversal;
use App\Models\Store;
use App\Models\StockTakeResult;
use App\Support\Pos\BusinessDate;
use App\Support\Quantity;
use App\Support\StockRepairs;
use Illuminate\Support\Facades\DB;

/**
 * Section G: things in the period somebody should look at and explain.
 *
 * None of these is wrong by itself — a void can be honest, a sale below cost
 * can be a clearance — but each is where money or stock leaves the books on
 * someone's say-so, so each is listed with who and when.
 */
final class StatementRedFlags
{
    /** A till sale synced this long after it was rung is listed. */
    public const LATE_SYNC_SECONDS = 3600;

    /** Lines listed per flag; the count is always the full number. */
    private const LIST_LIMIT = 100;

    /**
     * @return array<string, array{count: int, total?: float, items: list<array<string, mixed>>}>
     */
    public function for(Store $store, StatementPeriod $period): array
    {
        return [
            'reversals' => $this->reversals($store, $period),
            'below_cost' => $this->belowCost($store, $period),
            'late_syncs' => $this->lateSyncs($store, $period),
            'manual_adjustments' => $this->manualAdjustments($store, $period),
            'legacy_count_adjustments' => $this->legacyCountAdjustments($store, $period),
            'record_repairs' => $this->recordRepairs($store, $period),
            'own_count_approvals' => $this->ownCountApprovals($store, $period),
            'unfinished_picker_payments' => $this->unfinishedPickerPayments($store, $period),
        ];
    }

    /** Voids and returns: who, when, and how long after the sale. */
    public function reversals(Store $store, StatementPeriod $period): array
    {
        $rows = PosSaleReversal::query()
            ->forStore($store->id)
            ->between($period->from, $period->to)
            ->with(['sale:id,reference,completed_at,created_at,total,payment_method', 'performedBy:id,name'])
            ->orderBy('created_at')
            ->get();

        return [
            'count' => $rows->count(),
            'total' => round((float) $rows->sum('amount'), 2),
            'items' => $rows->take(self::LIST_LIMIT)->map(function (PosSaleReversal $reversal) {
                $rungAt = $reversal->sale?->completed_at ?? $reversal->sale?->created_at;

                return [
                    'date' => BusinessDate::of($reversal->created_at),
                    'type' => $reversal->type,
                    'sale' => $reversal->sale?->reference,
                    'payment_method' => $reversal->sale?->payment_method,
                    'amount' => round((float) $reversal->amount, 2),
                    'reason' => $reversal->reason,
                    'by' => $reversal->performedBy?->name,
                    'minutes_after_sale' => $rungAt ? (int) round($rungAt->diffInMinutes($reversal->created_at, true)) : null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * Sale lines that took in less than the goods cost. Uses the cost and net
     * money saved on the line at sale time (line_cost / net_total); a line with
     * no saved cost cannot be judged and is left to the Data health check.
     */
    public function belowCost(Store $store, StatementPeriod $period): array
    {
        $query = fn () => PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.store_id', $store->id)
            ->where('pos_sales.status', '!=', 'voided')
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$period->from, $period->to])
            ->whereNotNull('pos_sale_items.line_cost')
            ->whereNotNull('pos_sale_items.net_total')
            ->whereColumn('pos_sale_items.net_total', '<', 'pos_sale_items.line_cost');

        $count = $query()->count();
        $loss = (float) $query()->sum(DB::raw('pos_sale_items.line_cost - pos_sale_items.net_total'));

        $items = $query()
            ->orderByRaw('pos_sale_items.line_cost - pos_sale_items.net_total DESC')
            ->limit(self::LIST_LIMIT)
            ->get([
                'pos_sales.reference', 'pos_sales.completed_at', 'pos_sales.cashier_id',
                'pos_sale_items.product_name', 'pos_sale_items.quantity',
                'pos_sale_items.net_total', 'pos_sale_items.line_cost', 'pos_sale_items.cost_source',
            ]);

        $names = DB::table('users')->whereIn('id', $items->pluck('cashier_id')->filter())->pluck('name', 'id');

        return [
            'count' => $count,
            'total' => round($loss, 2),
            'items' => $items->map(fn ($line) => [
                'date' => BusinessDate::of($line->completed_at),
                'sale' => $line->reference,
                'product' => $line->product_name,
                'quantity' => Quantity::of($line->quantity),
                'sold_for' => round((float) $line->net_total, 2),
                'cost' => round((float) $line->line_cost, 2),
                'loss' => round((float) $line->line_cost - (float) $line->net_total, 2),
                'cost_source' => $line->cost_source,
                'by' => $names[$line->cashier_id] ?? null,
            ])->values()->all(),
        ];
    }

    /** Till sales that reached the server long after they were rung. */
    public function lateSyncs(Store $store, StatementPeriod $period): array
    {
        $rows = PosSale::query()
            ->where('store_id', $store->id)
            ->whereBetween('completed_at', [$period->from, $period->to])
            ->whereNotNull('synced_at')
            ->whereColumn('synced_at', '>', 'completed_at')
            ->with('cashier:id,name')
            ->orderBy('completed_at')
            ->get(['id', 'reference', 'cashier_id', 'total', 'completed_at', 'synced_at'])
            ->filter(fn (PosSale $sale) => $sale->completed_at->diffInSeconds($sale->synced_at, true) > self::LATE_SYNC_SECONDS)
            ->values();

        return [
            'count' => $rows->count(),
            'total' => round((float) $rows->sum('total'), 2),
            'items' => $rows->take(self::LIST_LIMIT)->map(fn (PosSale $sale) => [
                'date' => BusinessDate::of($sale->completed_at),
                'sale' => $sale->reference,
                'total' => round((float) $sale->total, 2),
                'hours_late' => round($sale->completed_at->diffInMinutes($sale->synced_at, true) / 60, 1),
                'by' => $sale->cashier?->name,
            ])->all(),
        ];
    }

    /** Stock changed by hand on the Stock Adjustment screen or the importer. */
    public function manualAdjustments(Store $store, StatementPeriod $period): array
    {
        return $this->ledgerFlag($store, $period, fn ($query) => $query
            ->where('transaction_type', 'stock_adjustment')
            ->whereNull('audit_session_id'));
    }

    /**
     * Stock changed by the old Inventory Count. When its two counters agreed it
     * corrected stock on the spot with no approval (reference "Inventory Count
     * #…"); those are marked approved_by_nobody.
     */
    public function legacyCountAdjustments(Store $store, StatementPeriod $period): array
    {
        // Record repairs once written as count corrections are not counts.
        $flag = $this->ledgerFlag($store, $period, fn ($query) => StockRepairs::except($query->where('transaction_type', 'audit_correction')));

        $flag['items'] = array_map(fn (array $item) => $item + [
            'approved_by_nobody' => str_starts_with((string) $item['reference'], 'Inventory Count #'),
        ], $flag['items']);
        $flag['approved_by_nobody'] = count(array_filter($flag['items'], fn ($item) => $item['approved_by_nobody']));

        return $flag;
    }

    /**
     * Stock changed by a data-repair command: fixing the records, not a count
     * ('stock_repair', or an older one written as a count correction).
     */
    public function recordRepairs(Store $store, StatementPeriod $period): array
    {
        return $this->ledgerFlag($store, $period, fn ($query) => StockRepairs::only($query));
    }

    /**
     * Money a picker paid that has not yet completed a unit, as it stood at the
     * period end. It is in somebody's hands but not in anyone's expected cash
     * until a later payment finishes the unit (Phase 6 fixes the counting).
     * Who took it and how are known only for payments recorded since
     * 2026-12-13; older ones show as unknown.
     */
    /**
     * Stock take counts approved by someone who counted them. Only the owner
     * may, with a note (Phase 5b); each is listed with that note.
     */
    public function ownCountApprovals(Store $store, StatementPeriod $period): array
    {
        $query = fn () => StockTakeResult::query()
            ->where('store_id', $store->id)
            ->where('status', StockTakeResult::STATUS_APPROVED)
            ->where('decided_own_count', true)
            ->whereBetween('approved_at', [$period->from, $period->to]);

        $rows = $query()
            ->with(['product:id,name', 'approver:id,name'])
            ->orderBy('approved_at')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'count' => $query()->count(),
            'units' => Quantity::of((float) $query()->sum('applied_adjustment_qty')),
            'items' => $rows->map(fn (StockTakeResult $row) => [
                'date' => BusinessDate::of($row->approved_at),
                'product' => $row->product?->name,
                'quantity' => Quantity::of($row->applied_adjustment_qty ?? 0),
                'value' => $row->unit_cost !== null ? round((float) ($row->applied_adjustment_qty ?? 0) * (float) $row->unit_cost, 2) : null,
                'by' => $row->approver?->name,
                'description' => 'Approved own count: '.($row->override_note ?? ''),
                'reason' => 'approved own count',
            ])->all(),
        ];
    }

    public function unfinishedPickerPayments(Store $store, StatementPeriod $period): array
    {
        $items = [];

        $pickings = Picking::query()
            ->forStore($store->id)
            ->where('taken_at', '<=', $period->to)
            ->with(['picker:id,name', 'items.product:id,name'])
            ->get();

        foreach ($pickings as $picking) {
            foreach ($picking->items as $item) {
                $rows = PickingLedgerEntry::query()
                    ->where('picking_item_id', $item->id)
                    ->where('created_at', '<=', $period->to)
                    ->with('user:id,name')
                    ->orderBy('id')
                    ->get();

                $payments = $rows->where('direction', PickingLedgerEntry::DIRECTION_PAYMENT);
                $banked = round((float) $payments->sum('amount') - (float) $payments->sum(fn ($row) => (float) $row->quantity * (float) $row->unit_price), 2);
                $held = Quantity::sub($item->quantity, $rows->sum('quantity'));

                if ($banked <= 0.009 || $held <= 0) {
                    continue;
                }

                $partials = $payments->filter(fn ($row) => (float) $row->quantity == 0.0);

                $items[] = [
                    'picker' => $picking->picker?->name,
                    'product' => $item->product?->name,
                    'banked' => $banked,
                    'units_still_out' => Quantity::of($held),
                    'collected_by' => $partials->map(fn ($row) => $row->collected_by ? ($row->user?->name ?? 'Unknown') : 'Unknown (before 13 Dec 2026)')->unique()->values()->all(),
                    'methods' => $partials->map(fn ($row) => $row->payment_method ?? 'unknown')->unique()->values()->all(),
                ];
            }
        }

        return [
            'count' => count($items),
            'total' => round(array_sum(array_column($items, 'banked')), 2),
            'items' => $items,
        ];
    }

    private function ledgerFlag(Store $store, StatementPeriod $period, callable $filter): array
    {
        $query = fn () => $filter(InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereBetween('occurred_at', [$period->from, $period->to]));

        $rows = $query()
            ->with(['product:id,name', 'user:id,name'])
            ->orderBy('occurred_at')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'count' => $query()->count(),
            'units' => Quantity::of((float) $query()->sum('quantity_change')),
            'items' => $rows->map(fn (InventoryLedger $row) => [
                'date' => BusinessDate::of($row->occurred_at),
                'product' => $row->product?->name,
                'quantity' => Quantity::of($row->quantity_change),
                'reason' => $row->reason_code,
                'reference' => $row->reference,
                'description' => $row->description,
                'by' => $row->user?->name,
            ])->all(),
        ];
    }
}

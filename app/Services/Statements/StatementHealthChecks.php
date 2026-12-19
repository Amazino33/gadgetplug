<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\InventoryLedger;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSyncRejection;
use App\Models\PosTillSyncState;
use App\Models\Product;
use App\Models\Store;
use App\Services\Inventory\UnrecordedStock;
use App\Support\Pos\BusinessDate;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Section H: automatic checks on whether the period's records can be trusted.
 *
 * Each check is a named public method returning the same shape, so the AI
 * assistant and the daily report can ask for one check without building a
 * statement:
 *
 *   key       stable identifier
 *   label     one plain-English line saying what was found
 *   count     how many records are affected (0 = all clear)
 *   severity  'problem' (figures are wrong until fixed), 'warning' (figures may
 *             be off), or 'info'
 *   items     up to LIST_LIMIT of the records behind it
 *
 * Nothing here writes anything.
 */
final class StatementHealthChecks
{
    private const LIST_LIMIT = 50;

    /**
     * Every check, in the order the statement shows them.
     *
     * @param  array{rows: list<array<string, mixed>>}  $stock  Section B, already built
     * @param  array{days: list<array<string, mixed>>}  $cashDays  Section D, already built
     * @return list<array<string, mixed>>
     */
    public function all(Store $store, StatementPeriod $period, array $stock, array $cashDays): array
    {
        return [
            $this->unexplainedStock($store),
            $this->negativeOpeningStock($stock),
            $this->negativeClosingStock($stock),
            $this->stockChangesWithoutMovement($store, $period),
            $this->salesWithoutStockMovement($store, $period),
            $this->salesWithNoStore($store, $period),
            $this->tillsHoldingUnsyncedSales($store),
            $this->refusedOfflineSales($store),
            $this->estimatedCostLines($store, $period),
            $this->cashDaysWithoutHandover($cashDays),
        ];
    }

    /**
     * Stock on the shelf today that the movement ledger does not account for:
     * current quantity minus the sum of every movement ever recorded here.
     * Usually stock entered before history was kept (a product created with
     * stock, the August branch migration); only a change in it over time means
     * something moved stock without a record.
     *
     * A product whose shelf an approved count has confirmed since, with the
     * gap unchanged, is no longer a warning (UnrecordedStock); it is named as
     * confirmed. "Count these products" on the statement makes that count.
     */
    public function unexplainedStock(Store $store): array
    {
        $rows = $this->unexplainedRows($store);
        $confirmed = UnrecordedStock::confirmed($store->id);

        [$settled, $open] = $rows->partition(fn (array $row) => $confirmed->has($row['product_id'])
            && abs((float) $row['unexplained'] - $confirmed[$row['product_id']]) < 0.0005);

        $open = $open->values();
        $also = $settled->isEmpty() ? '' : " {$settled->count()} more were confirmed by an approved count.";

        $check = $this->result(
            'unexplained_stock',
            $open->isEmpty()
                ? ($settled->isEmpty()
                    ? 'Every product\'s stock is fully explained by its movement history.'
                    : "Every product's stock is explained by its movement history or confirmed by an approved count ({$settled->count()} confirmed).")
                : "{$open->count()} product(s) hold stock with no movement record behind it (".Quantity::format($open->sum('unexplained'))." units in all). Usually stock entered before history was kept.".$also,
            $open->count(),
            'warning',
            $open->all(),
        );

        $check['confirmed'] = $settled->count();

        return $check;
    }

    /**
     * The products "Count these products" counts: those the warning lists.
     *
     * @return list<int>
     */
    public function unexplainedProductIds(Store $store): array
    {
        $confirmed = UnrecordedStock::confirmed($store->id);

        return $this->unexplainedRows($store)
            ->reject(fn (array $row) => $confirmed->has($row['product_id'])
                && abs((float) $row['unexplained'] - $confirmed[$row['product_id']]) < 0.0005)
            ->pluck('product_id')
            ->values()
            ->all();
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> */
    private function unexplainedRows(Store $store): \Illuminate\Support\Collection
    {
        $recorded = InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_change) as net')
            ->pluck('net', 'product_id');

        return DB::table('product_store_stock')
            ->join('products', 'products.id', '=', 'product_store_stock.product_id')
            ->where('product_store_stock.store_id', $store->id)
            ->where('products.is_service', false)
            ->get(['product_store_stock.product_id', 'products.name', 'product_store_stock.quantity'])
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'product' => $row->name,
                'on_shelf' => Quantity::of($row->quantity),
                'recorded' => Quantity::of((float) ($recorded[$row->product_id] ?? 0)),
                'unexplained' => Quantity::sub($row->quantity, (float) ($recorded[$row->product_id] ?? 0)),
            ])
            ->filter(fn (array $row) => abs((float) $row['unexplained']) > 0.0005)
            ->sortByDesc(fn (array $row) => abs((float) $row['unexplained']))
            ->values();
    }

    /** Products that started the period below zero: sold before stock was recorded, or a missing delivery. */
    public function negativeOpeningStock(array $stock): array
    {
        $rows = array_values(array_filter($stock['rows'], fn (array $row) => $row['opening'] < 0));

        return $this->result(
            'negative_opening',
            $rows === []
                ? 'No product started the period below zero.'
                : count($rows).' product(s) started the period below zero — sold before the stock was recorded, or a delivery is missing.',
            count($rows),
            'problem',
            array_map(fn (array $row) => ['product_id' => $row['product_id'], 'product' => $row['name'], 'opening' => $row['opening']], $rows),
        );
    }

    /** Products that ended the period below zero: more sold than the records say came in. */
    public function negativeClosingStock(array $stock): array
    {
        $rows = array_values(array_filter($stock['rows'], fn (array $row) => $row['closing'] < 0));

        return $this->result(
            'negative_closing',
            $rows === []
                ? 'No product ended the period below zero.'
                : count($rows).' product(s) ended the period below zero — more was sold than the records say came in. A delivery may be unrecorded; they count as nothing in the stock value.',
            count($rows),
            'warning',
            array_map(fn (array $row) => ['product_id' => $row['product_id'], 'product' => $row['name'], 'closing' => $row['closing']], $rows),
        );
    }

    /**
     * Stock totals that changed in the period with no matching movement.
     *
     * The product's own change log (activity_log, stock_quantity old → new)
     * against every ledger movement of that product in the same window. The log
     * records the total across all branches, so the ledger side is every branch
     * too. A difference is stock that moved without a ledger row.
     */
    public function stockChangesWithoutMovement(Store $store, StatementPeriod $period): array
    {
        $productIds = DB::table('product_store_stock')->where('store_id', $store->id)->pluck('product_id');

        $logged = [];

        Activity::query()
            ->where('subject_type', (new Product)->getMorphClass())
            ->whereIn('subject_id', $productIds)
            ->whereBetween('created_at', [$period->from, $period->to])
            ->orderBy('id')
            ->select(['id', 'subject_id', 'properties'])
            ->chunk(500, function ($activities) use (&$logged) {
                foreach ($activities as $activity) {
                    $new = $activity->properties['attributes']['stock_quantity'] ?? null;
                    $old = $activity->properties['old']['stock_quantity'] ?? null;

                    if ($new === null || $old === null) {
                        continue;
                    }

                    $logged[$activity->subject_id] = ($logged[$activity->subject_id] ?? 0) + ((float) $new - (float) $old);
                }
            });

        if ($logged === []) {
            return $this->result('stock_changes_without_movement', 'Every stock change in the period has a movement record.', 0, 'problem', []);
        }

        $ledger = InventoryLedger::query()
            ->whereIn('product_id', array_keys($logged))
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->whereBetween('created_at', [$period->from, $period->to])
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_change) as net')
            ->pluck('net', 'product_id');

        $names = Product::whereIn('id', array_keys($logged))->pluck('name', 'id');

        $rows = collect($logged)
            ->map(fn ($change, $productId) => [
                'product_id' => (int) $productId,
                'product' => $names[$productId] ?? null,
                'stock_changed_by' => Quantity::of($change),
                'movements_recorded' => Quantity::of((float) ($ledger[$productId] ?? 0)),
            ])
            ->filter(fn (array $row) => abs((float) $row['stock_changed_by'] - (float) $row['movements_recorded']) > 0.0005)
            ->values();

        return $this->result(
            'stock_changes_without_movement',
            $rows->isEmpty()
                ? 'Every stock change in the period has a movement record.'
                : "{$rows->count()} product(s) had stock changes in the period with no matching movement record.",
            $rows->count(),
            'problem',
            $rows->all(),
        );
    }

    /**
     * Units sold at the till against the stock the sales took off the shelf.
     * Picking settlements (PICK-…) are left out: their stock left when the goods
     * were picked. A difference is a sale that did not move stock, or the other
     * way round.
     */
    public function salesWithoutStockMovement(Store $store, StatementPeriod $period): array
    {
        $sold = PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->join('products', 'products.id', '=', 'pos_sale_items.product_id')
            ->where('pos_sales.store_id', $store->id)
            ->where('pos_sales.reference', 'not like', 'PICK-%')
            ->where('products.is_service', false)
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$period->from, $period->to])
            ->groupBy('pos_sale_items.product_id')
            ->selectRaw('pos_sale_items.product_id, SUM(pos_sale_items.quantity) as qty')
            ->pluck('qty', 'product_id');

        $moved = InventoryLedger::query()
            ->where('store_id', $store->id)
            ->where('transaction_type', 'pos_sale')
            ->whereBetween('occurred_at', [$period->from, $period->to])
            ->groupBy('product_id')
            ->selectRaw('product_id, -SUM(quantity_change) as qty')
            ->pluck('qty', 'product_id');

        $ids = $sold->keys()->merge($moved->keys())->unique();
        $names = Product::whereIn('id', $ids)->pluck('name', 'id');

        $rows = $ids
            ->map(fn ($productId) => [
                'product_id' => (int) $productId,
                'product' => $names[$productId] ?? null,
                'sold' => Quantity::of((float) ($sold[$productId] ?? 0)),
                'stock_taken' => Quantity::of((float) ($moved[$productId] ?? 0)),
            ])
            ->filter(fn (array $row) => abs((float) $row['sold'] - (float) $row['stock_taken']) > 0.0005)
            ->values();

        return $this->result(
            'sales_without_stock_movement',
            $rows->isEmpty()
                ? 'Every unit sold at the till took the same stock off the shelf.'
                : "{$rows->count()} product(s) where units sold and stock taken off the shelf disagree.",
            $rows->count(),
            'problem',
            $rows->all(),
        );
    }

    /** Sales of this business with no branch recorded: they appear in no branch's statement. */
    public function salesWithNoStore(Store $store, StatementPeriod $period): array
    {
        $rows = PosSale::query()
            ->where('vendor_id', $store->vendor_id)
            ->whereNull('store_id')
            ->whereBetween(DB::raw('COALESCE(completed_at, created_at)'), [$period->from, $period->to])
            ->get(['reference', 'total', 'completed_at', 'created_at']);

        return $this->result(
            'sales_with_no_store',
            $rows->isEmpty()
                ? 'Every sale of this business in the period names its branch.'
                : "{$rows->count()} sale(s) of this business have no branch, so they are in no branch's statement (₦".number_format((float) $rows->sum('total'), 2).').',
            $rows->count(),
            'warning',
            $rows->map(fn (PosSale $sale) => [
                'sale' => $sale->reference,
                'date' => BusinessDate::of($sale->completed_at ?? $sale->created_at),
                'total' => round((float) $sale->total, 2),
            ])->all(),
        );
    }

    /** Tills at this branch that last reported sales still waiting to sync. */
    public function tillsHoldingUnsyncedSales(Store $store): array
    {
        $rows = PosTillSyncState::query()
            ->where('store_id', $store->id)
            ->where('pending_sales', '>', 0)
            ->with('user:id,name')
            ->get();

        return $this->result(
            'tills_holding_sales',
            $rows->isEmpty()
                ? 'No till here reports sales still waiting to sync.'
                : "{$rows->count()} till(s) here last reported {$rows->sum('pending_sales')} sale(s) still waiting to sync — not in these figures yet.",
            (int) $rows->sum('pending_sales'),
            'warning',
            $rows->map(fn ($row) => [
                'device' => $row->device_id,
                'user' => $row->user?->name,
                'pending_sales' => (int) $row->pending_sales,
                'oldest_pending_at' => $row->oldest_pending_at?->toDateTimeString(),
                'reported_at' => $row->reported_at?->toDateTimeString(),
            ])->all(),
        );
    }

    /** Offline sales the server refused that never got in (Phase 1 log). */
    public function refusedOfflineSales(Store $store): array
    {
        $rows = PosSyncRejection::query()
            ->where('store_id', $store->id)
            ->outstanding()
            ->orderBy('sale_completed_at')
            ->get(['offline_id', 'status', 'reason', 'total', 'sale_completed_at', 'attempts']);

        return $this->result(
            'refused_offline_sales',
            $rows->isEmpty()
                ? 'No refused offline sales are still missing.'
                : "{$rows->count()} offline sale(s) were refused by the server and are still missing (₦".number_format((float) $rows->sum('total'), 2).'). Their goods have left.',
            $rows->count(),
            'problem',
            $rows->map(fn (PosSyncRejection $row) => [
                'sale_rung' => $row->sale_completed_at?->toDateTimeString(),
                'total' => $row->total !== null ? round((float) $row->total, 2) : null,
                'reason' => $row->reason,
                'tries' => $row->attempts,
            ])->all(),
        );
    }

    /** Sale lines whose cost is missing, estimated, or filled in later — profit on them is approximate. */
    public function estimatedCostLines(Store $store, StatementPeriod $period): array
    {
        $query = fn () => PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.store_id', $store->id)
            ->where('pos_sales.status', '!=', 'voided')
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$period->from, $period->to])
            ->where(fn ($query) => $query
                ->whereNull('pos_sale_items.line_cost')
                ->orWhere('pos_sale_items.cost_estimated', true)
                ->orWhereIn('pos_sale_items.cost_source', ['backfilled_history', 'backfilled_current']));

        $count = $query()->count();

        $bySource = $query()
            ->groupBy(DB::raw("CASE WHEN pos_sale_items.line_cost IS NULL THEN 'no_cost' ELSE COALESCE(pos_sale_items.cost_source, 'estimated') END"))
            ->selectRaw("CASE WHEN pos_sale_items.line_cost IS NULL THEN 'no_cost' ELSE COALESCE(pos_sale_items.cost_source, 'estimated') END as kind, COUNT(*) as line_count, SUM(pos_sale_items.net_total) as revenue")
            ->toBase()
            ->get()
            ->map(fn ($row) => ['kind' => $row->kind, 'lines' => (int) $row->line_count, 'revenue' => round((float) $row->revenue, 2)])
            ->all();

        return $this->result(
            'estimated_cost_lines',
            $count === 0
                ? 'Every sale line in the period carries the cost saved when it sold.'
                : "{$count} sale line(s) have no cost, an estimated cost, or a cost filled in later — profit on them is approximate.",
            $count,
            'warning',
            $bySource,
        );
    }

    /**
     * Days the tills took cash but nobody recorded handing any over. A day whose
     * only handovers were copied from the cash book and still wait for the
     * owner counts as recorded, awaiting confirmation — not missing.
     */
    public function cashDaysWithoutHandover(array $cashDays): array
    {
        $tookCash = array_filter($cashDays['days'], fn (array $day) => $day['takings'] > 0.009);

        $missing = array_values(array_filter($tookCash, fn (array $day) => $day['handovers'] === 0));

        // Copied from the cash book and waiting for the owner: recorded, not
        // missing. Listed apart so the owner sees what is left to confirm.
        $awaiting = array_values(array_filter(
            $tookCash,
            fn (array $day) => $day['handovers'] > 0 && ($day['book_pending_handovers'] ?? 0) === $day['handovers'],
        ));

        $label = $missing === []
            ? 'Every day with cash takings has a handover recorded.'
            : count($missing).' day(s) took cash with no handover recorded that day.';

        if ($awaiting !== []) {
            $label .= ' '.count($awaiting).' day(s) recorded from the cash book, awaiting the owner\'s confirmation.';
        }

        $result = $this->result(
            'cash_days_without_handover',
            $label,
            count($missing),
            'info',
            [
                ...array_map(fn (array $day) => ['date' => $day['date'], 'takings' => $day['takings'], 'status' => 'missing'], $missing),
                ...array_map(fn (array $day) => ['date' => $day['date'], 'takings' => $day['takings'], 'status' => 'awaiting_confirmation', 'book' => $day['book']], $awaiting),
            ],
        );

        $result['awaiting_confirmation'] = count($awaiting);

        if ($result['severity'] === 'ok' && $awaiting !== []) {
            $result['severity'] = 'info';
        }

        return $result;
    }

    private function result(string $key, string $label, int $count, string $severity, array $items): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'count' => $count,
            'severity' => $count === 0 ? 'ok' : $severity,
            'items' => array_slice(array_values($items), 0, self::LIST_LIMIT),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\AuditSession;
use App\Models\InventoryLedger;
use App\Models\Product;
use App\Models\Store;
use App\Support\Pos\BusinessDate;
use App\Support\Quantity;
use App\Support\StockRepairs;
use Illuminate\Support\Facades\DB;

/**
 * Section B: every product's stock through the period, from the movement ledger.
 *
 * closing = stock now − every movement after the period
 * opening = closing − every movement inside the period
 *
 * so opening + the movements shown = closing, always, product by product. This
 * is the same "work back from the live row" rule StockAtTime uses; it is done
 * here in bulk rather than one product at a time. Reservations are left out:
 * they earmark stock without moving it (InventoryLedger::RESERVATION_ONLY_TYPES).
 *
 * A movement belongs to the period by occurred_at (when the goods moved — a till
 * sale synced late is filed under when it was rung), which the ledger model
 * always fills.
 */
final class StatementStock
{
    /** Ledger type → column on the statement. store_transfer is split by sign. */
    private const COLUMN = [
        'restock' => 'received',
        'pos_sale' => 'sold',
        'dispatched' => 'sold',
        'online_sale' => 'sold',
        'pos_void' => 'returned',
        'pos_return' => 'returned',
        'online_return' => 'returned',
        'refund' => 'returned',
        'picking_out' => 'picking_out',
        'picking_return' => 'picking_back',
        'count_adjustment' => 'adjusted_count',
        'audit_correction' => 'adjusted_legacy_count',
        'stock_adjustment' => 'adjusted_manual',
        // Fixing the records, not a count or a hand adjustment.
        'stock_repair' => 'other',
    ];

    public const COLUMNS = [
        'received', 'transfer_in', 'transfer_out', 'sold', 'returned',
        'picking_out', 'picking_back', 'adjusted_count', 'adjusted_manual', 'adjusted_legacy_count', 'other',
    ];

    /**
     * @return array{rows: list<array<string, mixed>>, totals: array<string, float|int>, value_basis: string}
     */
    public function for(Store $store, StatementPeriod $period): array
    {
        $movements = $this->movementsInPeriod($store, $period);
        $after = $this->netAfter($store, $period);
        $now = DB::table('product_store_stock')->where('store_id', $store->id)->pluck('quantity', 'product_id');

        $productIds = collect(array_keys($movements))
            ->merge($now->keys())
            ->merge(array_keys($after))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'name', 'sku', 'cost_price', 'price', 'is_service'])
            ->keyBy('id');

        $counts = $this->lastCounts($store, $period, $productIds->all());

        $rows = [];

        foreach ($productIds as $productId) {
            $product = $products->get($productId);

            if (! $product || $product->is_service) {
                continue;
            }

            $columns = array_fill_keys(self::COLUMNS, 0);

            foreach ($movements[$productId] ?? [] as $column => $qty) {
                $columns[$column] = Quantity::add($columns[$column], $qty);
            }

            $inPeriod = array_sum($columns);
            $closing = Quantity::sub($now[$productId] ?? 0, $after[$productId] ?? 0);
            $opening = Quantity::sub($closing, $inPeriod);

            if ($opening == 0 && $closing == 0 && ! isset($movements[$productId])) {
                continue;
            }

            $cost = $product->cost_price !== null ? (float) $product->cost_price : null;

            $rows[] = [
                'product_id' => $productId,
                'name' => $product->name,
                'sku' => $product->sku,
                'opening' => Quantity::of($opening),
                ...array_map(fn ($qty) => Quantity::of($qty), $columns),
                'closing' => Quantity::of($closing),
                'unit_cost' => $cost,
                'closing_value' => $cost !== null ? round(max(0, $closing) * $cost, 2) : null,
                'last_count' => $counts[$productId] ?? null,
            ];
        }

        usort($rows, fn (array $a, array $b) => strcasecmp((string) $a['name'], (string) $b['name']));

        $totals = ['products' => count($rows)];

        foreach (['opening', ...self::COLUMNS, 'closing'] as $column) {
            $totals[$column] = Quantity::of(array_sum(array_column($rows, $column)));
        }

        $totals['closing_value'] = round(array_sum(array_map(fn ($row) => $row['closing_value'] ?? 0, $rows)), 2);
        $totals['uncosted_products'] = count(array_filter($rows, fn ($row) => $row['unit_cost'] === null && $row['closing'] != 0));
        $totals['negative_opening'] = count(array_filter($rows, fn ($row) => $row['opening'] < 0));
        $totals['negative_closing'] = count(array_filter($rows, fn ($row) => $row['closing'] < 0));
        // Units actually on the shelf: a product below zero holds none, and
        // must not cancel out another product's real stock in the total.
        $totals['closing_on_shelf'] = Quantity::of(array_sum(array_map(fn ($row) => max(0, $row['closing']), $rows)));

        return [
            'rows' => $rows,
            'totals' => $totals,
            // Honest labelling: a product's cost price today, not what the
            // units on the shelf actually cost when they arrived.
            'value_basis' => 'closing units × each product\'s cost price today; negative stock counts as nothing',
        ];
    }

    /**
     * Movements inside the period, by product and statement column.
     *
     * @return array<int, array<string, float|int>>
     */
    private function movementsInPeriod(Store $store, StatementPeriod $period): array
    {
        $rows = InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->whereBetween('occurred_at', [$period->from, $period->to])
            ->groupBy('product_id', 'transaction_type', DB::raw('CASE WHEN audit_session_id IS NULL THEN 0 ELSE 1 END'), DB::raw(StockRepairs::sqlFlag()))
            ->selectRaw('product_id, transaction_type')
            ->selectRaw('CASE WHEN audit_session_id IS NULL THEN 0 ELSE 1 END as from_count')
            ->selectRaw(StockRepairs::sqlFlag().' as is_repair')
            ->selectRaw('SUM(CASE WHEN quantity_change > 0 THEN quantity_change ELSE 0 END) as qty_in')
            ->selectRaw('SUM(CASE WHEN quantity_change < 0 THEN quantity_change ELSE 0 END) as qty_out')
            ->toBase()
            ->get();

        $movements = [];

        foreach ($rows as $row) {
            $productId = (int) $row->product_id;
            $in = (float) $row->qty_in;
            $out = (float) $row->qty_out;

            if ($row->transaction_type === 'store_transfer') {
                $this->add($movements, $productId, 'transfer_in', $in);
                $this->add($movements, $productId, 'transfer_out', $out);

                continue;
            }

            // A record repair (new type, or an old one written as a count
            // correction) is not a count: it goes under Other.
            $column = (int) $row->is_repair === 1 ? 'other' : (self::COLUMN[$row->transaction_type] ?? 'other');

            // A stock take's damaged/expired write-off is a stock_adjustment
            // tied to the approved count's audit line: it belongs with the
            // approved count, not with hand-made adjustments.
            if ($column === 'adjusted_manual' && (int) $row->from_count === 1) {
                $column = 'adjusted_count';
            }

            $this->add($movements, $productId, $column, $in + $out);
        }

        return $movements;
    }

    /**
     * Net movement after the period ends, by product.
     *
     * @return array<int, float>
     */
    private function netAfter(Store $store, StatementPeriod $period): array
    {
        return InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->where('occurred_at', '>', $period->to)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_change) as net')
            ->pluck('net', 'product_id')
            ->map(fn ($net) => (float) $net)
            ->all();
    }

    /**
     * The latest count of each product at this branch on or before the period
     * end, from audit_sessions — the line every count system writes (the old
     * Inventory Count, Stock Take approvals, physical counts).
     *
     * @param  list<int>  $productIds
     * @return array<int, array{date: string, counted: float|int, system: float|int|null, variance: float|int|null, status: string}>
     */
    private function lastCounts(Store $store, StatementPeriod $period, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $lines = AuditSession::query()
            ->where('vendor_id', $store->vendor_id)
            ->whereIn('product_id', $productIds)
            ->where('created_at', '<=', $period->to)
            ->with(['countSession:id,store_id', 'stockTakeTask:id,store_id', 'product:id,store_id'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $latest = [];

        foreach ($lines as $line) {
            $storeId = $line->stockTakeTask?->store_id ?? $line->countSession?->store_id ?? $line->product?->store_id;

            if ((int) $storeId !== (int) $store->id) {
                continue;
            }

            $latest[(int) $line->product_id] = [
                'date' => BusinessDate::of($line->created_at),
                'counted' => $line->countedQuantity(),
                'system' => $line->system_quantity !== null ? Quantity::of($line->system_quantity) : null,
                'variance' => $line->countedVariance(),
                'status' => (string) $line->status,
            ];
        }

        return $latest;
    }

    /** @param  array<int, array<string, float|int>>  $movements */
    private function add(array &$movements, int $productId, string $column, float $qty): void
    {
        if ($qty == 0.0) {
            return;
        }

        $movements[$productId][$column] = Quantity::add($movements[$productId][$column] ?? 0, $qty);
    }
}

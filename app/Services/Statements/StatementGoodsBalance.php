<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Models\AuditSession;
use App\Models\InventoryLedger;
use App\Models\OrderItemStoreAllocation;
use App\Models\PickingLedgerEntry;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\Store;
use App\Services\Reporting\PosReturnCosts;
use App\Services\Reporting\SalesReportService;
use App\Support\Pos\BusinessDate;
use App\Support\Quantity;
use App\Support\StockRepairs;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The goods half of the Final balance: what the branch was responsible for,
 * what it can account for, and the difference, at cost.
 *
 *   responsible for = opening (on the shelf + with pickers)
 *                   + received (deliveries, transfers in, stock added by hand)
 *   accounted for   = sold (the cost of goods in profit: till, online and
 *                     picker sales, less returns, at the cost saved on each
 *                     sale line) + sold with no cost saved + cost price
 *                     changes + sent to other branches + written off + with
 *                     pickers at the end + on the shelf at the end
 *   missing goods   = responsible for − accounted for
 *
 * "On the shelf at the end" is the stock figure after approved counts, so the
 * difference is exactly what the approved counts in the window found missing
 * (or extra). A count still waiting for a decision changes nothing here. A
 * product nobody counted can only show zero missing, which would be a lie, so
 * the products not counted are listed apart and their missing goods are
 * unknown; with no count at all, missing goods are unknown, never 0.
 *
 * The window is the period. When no approved count falls inside it but one
 * came after it ended, the window runs on to the end of that count's day, and
 * says so: the count measured what went missing up to the day it was made.
 *
 * Sold is exactly the cost of goods in profit for the same days. Stock is
 * valued at each product's cost price today: the cost batches keep only what is
 * left of each batch now, not what was on hand on a past date, so they cannot
 * value opening or closing stock as at those dates. The gap between the two
 * bases is its own line, "cost price changes": for every sale line (and
 * return) in the window, quantity × today's cost − the cost saved on the line.
 * So the box adds up and each figure means one thing.
 */
final class StatementGoodsBalance
{
    /** Sales and their reversals: the sale lines value these (see sold()). */
    private const SALES = ['pos_sale', 'dispatched', 'online_sale', 'pos_void', 'pos_return', 'online_return', 'refund'];

    /** Approved counts correct stock with these. Their net is what the counts found. */
    private const COUNT = ['count_adjustment', 'audit_correction'];

    /** Only used to work out what the pickers hold; their own lines show the rest. */
    private const PICKING = ['picking_out', 'picking_return'];

    public function __construct(private readonly SalesReportService $sales) {}

    /** @return array<string, mixed> */
    public function for(Store $store, StatementPeriod $period): array
    {
        [$window, $countEvidence] = $this->window($store, $period);

        $moves = $this->movements($store, $window);
        $closing = $this->closingUnits($store, $window->to);
        $inWindow = $this->netInWindow($store, $window);
        $pickers = $this->pickers($store, $window);

        $productIds = collect(array_keys($moves))
            ->merge(array_keys($closing))
            ->merge(array_keys($pickers['start']))
            ->merge(array_keys($pickers['end']))
            ->merge(array_keys($pickers['written_off']))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'cost_price', 'is_service'])
            ->keyBy('id');

        $counted = $countEvidence->pluck('product_id')->unique()->flip();

        $lines = array_fill_keys([
            'opening_shelf', 'opening_with_pickers', 'received', 'transfers_in', 'added_by_hand',
            'transfers_out', 'written_off', 'with_pickers_end', 'on_shelf_end', 'found_by_counts', 'record_repairs',
        ], 0.0);

        $uncosted = 0;
        $belowZero = 0.0;
        $notCounted = ['products' => 0, 'value' => 0.0];
        $withStock = 0;

        foreach ($productIds as $productId) {
            $product = $products->get($productId);

            if (! $product || $product->is_service) {
                continue;
            }

            $m = $moves[$productId] ?? [];
            $end = $closing[$productId] ?? 0;
            $start = Quantity::sub($end, $inWindow[$productId] ?? 0);

            $units = [
                'opening_shelf' => $start,
                'opening_with_pickers' => $pickers['start'][$productId] ?? 0,
                'received' => $m['received'] ?? 0,
                'transfers_in' => $m['transfers_in'] ?? 0,
                'added_by_hand' => $m['added_by_hand'] ?? 0,
                'transfers_out' => $m['transfers_out'] ?? 0,
                'written_off' => Quantity::add($m['written_off'] ?? 0, $pickers['written_off'][$productId] ?? 0),
                'with_pickers_end' => $pickers['end'][$productId] ?? 0,
                'on_shelf_end' => $end,
                'found_by_counts' => $m['found_by_counts'] ?? 0,
                // Out positive: what repairs took off the records (not a count).
                'record_repairs' => -1 * (float) ($m['repairs'] ?? 0),
            ];

            if (array_filter($units, fn ($qty) => $qty != 0) === [] && ! isset($moves[$productId])) {
                continue;
            }

            $holds = $units['on_shelf_end'] > 0 || $units['with_pickers_end'] > 0;
            $withStock += $holds ? 1 : 0;

            if ($product->cost_price === null) {
                $uncosted++;

                continue;
            }

            $cost = (float) $product->cost_price;

            foreach ($units as $key => $qty) {
                $lines[$key] += (float) $qty * $cost;
            }

            if ($units['on_shelf_end'] < 0) {
                $belowZero += (float) $units['on_shelf_end'] * $cost;
            }

            if ($holds && ! $counted->has($productId)) {
                $notCounted['products']++;
                $notCounted['value'] += max(0, (float) $units['on_shelf_end']) * $cost;
            }
        }

        $lines = array_map(fn (float $value) => round($value, 2), $lines);
        $sold = $this->sold($store, $window);

        $responsible = round($lines['opening_shelf'] + $lines['opening_with_pickers'] + $lines['received']
            + $lines['transfers_in'] + $lines['added_by_hand'], 2);

        $accounted = round($sold['cogs'] + $sold['no_cost'] + $sold['price_changes'] + $lines['transfers_out']
            + $lines['written_off'] + $lines['record_repairs'] + $lines['with_pickers_end'] + $lines['on_shelf_end'], 2);

        $difference = round($responsible - $accounted, 2);

        $productsCounted = $counted->count();
        $coverage = match (true) {
            // Nothing on the shelf or with pickers: nothing to count.
            $productsCounted === 0 && $withStock === 0 => 'no_stock',
            $productsCounted === 0 => 'not_counted',
            $notCounted['products'] > 0 => 'partial',
            default => 'counted',
        };

        $countDays = $countEvidence->pluck('day')->unique()->sort()->values();

        return [
            'window' => [
                'from_date' => $window->fromDate,
                'to_date' => $window->toDate,
                // The count came after the period: the window runs on to it.
                'extended' => $window->toDate !== $period->toDate,
            ],
            'responsible' => [
                'opening_shelf' => $lines['opening_shelf'],
                'opening_with_pickers' => $lines['opening_with_pickers'],
                'received' => $lines['received'],
                'transfers_in' => $lines['transfers_in'],
                'added_by_hand' => $lines['added_by_hand'],
                'total' => $responsible,
            ],
            'accounted' => [
                // The cost of goods in profit for these days, exactly.
                'sold' => $sold['cogs'],
                // Sale lines with no cost saved, at today's cost.
                'sold_no_cost' => $sold['no_cost'],
                // Today's cost − the cost saved, over the same sale lines.
                'cost_price_changes' => $sold['price_changes'],
                'transfers_out' => $lines['transfers_out'],
                'written_off' => $lines['written_off'],
                // Record repairs: fixing the records, not a count. Positive
                // when they took stock off the books, negative when they added.
                'record_repairs' => $lines['record_repairs'],
                'with_pickers_end' => $lines['with_pickers_end'],
                'on_shelf_end' => $lines['on_shelf_end'],
                'total' => $accounted,
            ],
            // Positive: goods missing. Negative: more found than the books had.
            // Null while nothing was counted: unknown, never 0.
            'missing' => $coverage === 'not_counted' ? null : $difference,
            'difference' => $difference,
            // What the approved counts' stock corrections add up to. Equal to the
            // difference when the records agree; the rest is records (sales,
            // pickings, stock movements) that do not match each other.
            'found_by_counts' => round(-1 * $lines['found_by_counts'], 2),
            'records_gap' => round($difference + $lines['found_by_counts'], 2),
            'coverage' => $coverage,
            'counts' => [
                'products_counted' => $productsCounted,
                'products_holding_stock' => $withStock,
                'first_day' => $countDays->first(),
                'last_day' => $countDays->last(),
            ],
            'not_counted' => [
                'products' => $notCounted['products'],
                'value' => round($notCounted['value'], 2),
            ],
            'uncosted_products' => $uncosted,
            'sold_lines_without_any_cost' => $sold['unvalued_lines'],
            // Products below zero count as negative on the shelf here (the sum
            // needs it); the stock section counts them as nothing.
            'below_zero_on_shelf' => round($belowZero, 2),
            'value_basis' => 'units × each product\'s cost price today',
        ];
    }

    /**
     * The window, and the evidence of approved counts in it: which products,
     * on which days.
     *
     * @return array{0: StatementPeriod, 1: Collection<int, array{product_id: int, day: string}>}
     */
    private function window(Store $store, StatementPeriod $period): array
    {
        $inPeriod = $this->countEvidence($store, $period->from, $period->to);

        if ($inPeriod->isNotEmpty()) {
            return [$period, $inPeriod];
        }

        $after = $this->countEvidence($store, $period->to, now(), afterOnly: true);

        if ($after->isEmpty()) {
            return [$period, $after];
        }

        $countDay = $after->sortBy('day')->first()['day'];

        return [
            StatementPeriod::custom($period->fromDate, $countDay),
            $after->where('day', $countDay)->values(),
        ];
    }

    /**
     * Products counted and approved at this branch between two moments, by day.
     *
     * Two records show it: a settled count line (verified by two counters,
     * decided by a manager, or an approved stock take — dated when it became
     * final, which is when the stock was corrected), and the stock correction
     * an approved count writes. Either is enough; a count that matched the
     * books writes no correction, and an old count may have no line here.
     *
     * @return Collection<int, array{product_id: int, day: string}>
     */
    private function countEvidence(Store $store, CarbonInterface $from, CarbonInterface $to, bool $afterOnly = false): Collection
    {
        $between = fn ($q, string $column) => $afterOnly
            ? $q->where($column, '>', $from)->where($column, '<=', $to)
            : $q->whereBetween($column, [$from, $to]);

        $lines = AuditSession::query()
            ->where('vendor_id', $store->vendor_id)
            ->whereIn('status', ['verified', 'resolved_by_override'])
            ->where(fn ($q) => $between($q, 'updated_at'))
            ->with(['countSession:id,store_id', 'stockTakeTask:id,store_id', 'product:id,store_id'])
            ->get()
            ->filter(fn (AuditSession $line) => (int) ($line->stockTakeTask?->store_id ?? $line->countSession?->store_id ?? $line->product?->store_id) === (int) $store->id)
            ->map(fn (AuditSession $line) => ['product_id' => (int) $line->product_id, 'day' => BusinessDate::of($line->updated_at)]);

        $corrections = InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereIn('transaction_type', self::COUNT)
            ->where(fn ($q) => StockRepairs::except($q))
            ->where(fn ($q) => $between($q, 'occurred_at'))
            ->get(['product_id', 'occurred_at'])
            ->map(fn (InventoryLedger $row) => ['product_id' => (int) $row->product_id, 'day' => BusinessDate::of($row->occurred_at)]);

        return $lines->concat($corrections)->values();
    }

    /**
     * Movements in the window, by product and line, in units, each line
     * positive in its own direction.
     *
     * @return array<int, array<string, float|int>>
     */
    private function movements(Store $store, StatementPeriod $window): array
    {
        $rows = InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->whereBetween('occurred_at', [$window->from, $window->to])
            ->groupBy('product_id', 'transaction_type', DB::raw('CASE WHEN audit_session_id IS NULL THEN 0 ELSE 1 END'), DB::raw(StockRepairs::sqlFlag()))
            ->selectRaw('product_id, transaction_type')
            ->selectRaw('CASE WHEN audit_session_id IS NULL THEN 0 ELSE 1 END as from_count')
            ->selectRaw(StockRepairs::sqlFlag().' as is_repair')
            ->selectRaw('SUM(CASE WHEN quantity_change > 0 THEN quantity_change ELSE 0 END) as qty_in')
            ->selectRaw('SUM(CASE WHEN quantity_change < 0 THEN quantity_change ELSE 0 END) as qty_out')
            ->toBase()
            ->get();

        $moves = [];

        foreach ($rows as $row) {
            $id = (int) $row->product_id;
            $in = (float) $row->qty_in;
            $out = -1 * (float) $row->qty_out;
            $type = (string) $row->transaction_type;

            match (true) {
                // A record repair, new type or old: never found by a count.
                (int) $row->is_repair === 1 => $this->add($moves, $id, 'repairs', $in - $out),
                $type === 'restock' => $this->add($moves, $id, 'received', $in - $out),
                $type === 'store_transfer' => [$this->add($moves, $id, 'transfers_in', $in), $this->add($moves, $id, 'transfers_out', $out)],
                in_array($type, self::COUNT, true) => $this->add($moves, $id, 'found_by_counts', $in - $out),
                in_array($type, self::SALES, true), in_array($type, self::PICKING, true) => $moves[$id] ??= [],
                // A stock take's damaged/expired write-off, a write-off by hand,
                // and anything else: out is written off, in is added by hand.
                default => [$this->add($moves, $id, 'added_by_hand', $in), $this->add($moves, $id, 'written_off', $out)],
            };
        }

        return $moves;
    }

    /** @return array<int, float|int> stock at the end of the window, by product */
    private function closingUnits(Store $store, CarbonInterface $end): array
    {
        $now = DB::table('product_store_stock')->where('store_id', $store->id)->pluck('quantity', 'product_id');

        $after = InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->where('occurred_at', '>', $end)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_change) as net')
            ->pluck('net', 'product_id');

        $closing = [];

        foreach ($now->keys()->merge($after->keys())->unique() as $id) {
            $closing[(int) $id] = Quantity::sub($now[$id] ?? 0, $after[$id] ?? 0);
        }

        return $closing;
    }

    /** @return array<int, float|int> net movement inside the window, by product */
    private function netInWindow(Store $store, StatementPeriod $window): array
    {
        return InventoryLedger::query()
            ->where('store_id', $store->id)
            ->whereNotIn('transaction_type', InventoryLedger::RESERVATION_ONLY_TYPES)
            ->whereBetween('occurred_at', [$window->from, $window->to])
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_change) as net')
            ->pluck('net', 'product_id')
            ->map(fn ($net) => Quantity::of((float) $net))
            ->all();
    }

    /**
     * What pickers from this branch held at the start and end of the window,
     * and what was written off inside it, in units, by product.
     * Held = taken out − paid for − brought back − written off. What they paid
     * for is a sale (PICK-…) with its own line, so it is in sold().
     *
     * @return array{start: array<int, float>, end: array<int, float>, written_off: array<int, float>}
     */
    private function pickers(Store $store, StatementPeriod $window): array
    {
        $taken = fn (string $op, CarbonInterface $at) => DB::table('picking_items')
            ->join('pickings', 'pickings.id', '=', 'picking_items.picking_id')
            ->where('pickings.store_id', $store->id)
            ->where('pickings.taken_at', $op, $at)
            ->groupBy('picking_items.product_id')
            ->selectRaw('picking_items.product_id, SUM(picking_items.quantity) as qty')
            ->pluck('qty', 'product_id');

        $entries = fn () => DB::table('picking_ledger_entries')
            ->join('picking_items', 'picking_items.id', '=', 'picking_ledger_entries.picking_item_id')
            ->join('pickings', 'pickings.id', '=', 'picking_items.picking_id')
            ->where('pickings.store_id', $store->id)
            ->whereIn('picking_ledger_entries.direction', PickingLedgerEntry::DIRECTIONS)
            ->groupBy('picking_items.product_id');

        $settled = fn (string $op, CarbonInterface $at) => $entries()
            ->where('picking_ledger_entries.created_at', $op, $at)
            ->selectRaw('picking_items.product_id, SUM(picking_ledger_entries.quantity) as qty')
            ->pluck('qty', 'product_id');

        $held = function ($taken, $settled): array {
            $held = [];

            foreach ($taken->keys()->merge($settled->keys())->unique() as $id) {
                $qty = Quantity::sub((float) ($taken[$id] ?? 0), (float) ($settled[$id] ?? 0));

                if ($qty != 0) {
                    $held[(int) $id] = $qty;
                }
            }

            return $held;
        };

        $inWindow = fn (string $direction) => $entries()
            ->where('picking_ledger_entries.direction', $direction)
            ->whereBetween('picking_ledger_entries.created_at', [$window->from, $window->to])
            ->selectRaw('picking_items.product_id, SUM(picking_ledger_entries.quantity) as qty')
            ->pluck('qty', 'product_id')
            ->mapWithKeys(fn ($qty, $id) => [(int) $id => Quantity::of((float) $qty)])
            ->filter(fn ($qty) => $qty != 0)
            ->all();

        return [
            'start' => $held($taken('<', $window->from), $settled('<', $window->from)),
            'end' => $held($taken('<=', $window->to), $settled('<=', $window->to)),
            'written_off' => $inWindow(PickingLedgerEntry::DIRECTION_WRITEOFF),
        ];
    }

    /**
     * Sold goods in the window, from the sale lines.
     *
     * cogs is SalesReportService's cost for the same days and branch — the
     * figure profit uses. The same lines (and returns, taken back at the rate
     * their sale saved) are then valued at today's cost price: the difference is
     * the cost price change. Lines with no cost saved are left out of cogs, so
     * they are valued at today's cost on their own line.
     *
     * @return array{cogs: float, no_cost: float, price_changes: float, unvalued_lines: int}
     */
    private function sold(Store $store, StatementPeriod $window): array
    {
        $cogs = round((float) $this->sales->summary($store->vendor_id, $window->from, $window->to, $store->id)['cost'], 2);

        /** @var list<array{0: int, 1: float, 2: ?float}> $lines product, units (returns negative), saved cost */
        $lines = [];

        PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.vendor_id', $store->vendor_id)
            ->where('pos_sales.store_id', $store->id)
            ->where('pos_sales.status', '!=', 'voided')
            ->whereBetween(DB::raw('COALESCE(pos_sales.completed_at, pos_sales.created_at)'), [$window->from, $window->to])
            ->toBase()
            ->get(['pos_sale_items.product_id', 'pos_sale_items.quantity', 'pos_sale_items.line_cost'])
            ->each(function ($row) use (&$lines) {
                $lines[] = [(int) $row->product_id, (float) $row->quantity, $row->line_cost !== null ? (float) $row->line_cost : null];
            });

        foreach (PosReturnCosts::forReturns(PosReturnCosts::query($store->vendor_id, $window->from, $window->to, $store->id)->get()) as $return) {
            foreach ($return['lines'] as $line) {
                $lines[] = [(int) $line['product_id'], -1 * (float) $line['quantity'], $line['cost'] !== null ? -1 * (float) $line['cost'] : null];
            }
        }

        // Online: what this branch supplied (allocations), as the profit reads it.
        OrderItemStoreAllocation::query()
            ->join('order_items', 'order_items.id', '=', 'order_item_store_allocations.order_item_id')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_item_store_allocations.store_id', $store->id)
            ->where('order_items.vendor_id', $store->vendor_id)
            ->whereNotNull('orders.revenue_recognized_at')
            ->whereBetween('orders.revenue_recognized_at', [$window->from, $window->to])
            ->where('orders.status', '!=', 'cancelled')
            ->toBase()
            ->get(['order_items.product_id', 'order_item_store_allocations.quantity as units', 'order_items.quantity as line_units', 'order_items.cost_total', 'order_items.unit_cost'])
            ->each(function ($row) use (&$lines) {
                $units = (float) $row->units;
                $saved = match (true) {
                    (float) $row->cost_total > 0 && (float) $row->line_units > 0 => (float) $row->cost_total * $units / (float) $row->line_units,
                    (float) $row->unit_cost > 0 => $units * (float) $row->unit_cost,
                    default => null,
                };
                $lines[] = [(int) $row->product_id, $units, $saved];
            });

        $today = Product::query()
            ->whereIn('id', array_unique(array_column($lines, 0)))
            ->pluck('cost_price', 'id');

        $costedToday = 0.0;
        $noCost = 0.0;
        $unvalued = 0;

        foreach ($lines as [$productId, $units, $saved]) {
            $price = $today[$productId] ?? null;

            if ($saved !== null) {
                // No cost price today: no change can be measured; keep the saved cost.
                $costedToday += $price !== null ? $units * (float) $price : $saved;
            } elseif ($price !== null) {
                $noCost += $units * (float) $price;
            } else {
                $unvalued++;
            }
        }

        return [
            'cogs' => $cogs,
            'no_cost' => round($noCost, 2),
            'price_changes' => round($costedToday - $cogs, 2),
            'unvalued_lines' => $unvalued,
        ];
    }

    /** @param  array<int, array<string, float|int>>  $moves */
    private function add(array &$moves, int $productId, string $line, float $qty): void
    {
        if ($qty == 0.0) {
            return;
        }

        $moves[$productId][$line] = Quantity::add($moves[$productId][$line] ?? 0, $qty);
    }
}

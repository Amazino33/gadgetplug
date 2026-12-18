<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Category;
use App\Models\InventoryLedger;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\User;
use App\Models\VendorActivity;
use App\Support\Quantity;
use Illuminate\Support\Carbon;

/**
 * Everything that has happened to one product, newest first, for the product
 * page's History tab. Read from what the app already keeps:
 *
 *  - inventory_ledgers       every stock movement: sales, purchases, voids,
 *                            returns, transfers, adjustments and counts
 *  - activity_log            the product's own edits (name, SKU, status...),
 *                            its creation, and barcode / selling-unit changes
 *                            (ProductActivityLog)
 *  - product_barcodes        barcodes added before barcode changes were logged
 *
 * The log also notes every stock_quantity change; those lines are dropped
 * because the ledger already shows the movement with its reason. Price and
 * cost edits are read from the activity log.
 *
 * Pages are cut by time: each source returns its newest rows older than the
 * cursor, and only entries every unfinished source has reached are shown.
 */
final class ProductHistory
{
    public const PAGE = 40;

    public const FILTERS = [
        'all'         => 'All',
        'in'          => 'Stock in',
        'out'         => 'Stock out',
        'corrections' => 'Corrections',
        'edits'       => 'Edits & prices',
        'barcodes'    => 'Barcodes & units',
    ];

    private const CORRECTION_TYPES = ['audit_correction', 'stock_adjustment', 'count_adjustment', 'stock_repair'];

    private const LEDGER_LABELS = [
        'online_sale'          => 'Sold online',
        'pos_sale'             => 'Sold at the till',
        'pos_void'             => 'Till sale voided',
        'pos_return'           => 'Returned at the till',
        'restock'              => 'Stock received',
        'audit_correction'     => 'Audit correction',
        'stock_repair'         => 'Record repair (not a count)',
        'refund'               => 'Refunded',
        'reserved'             => 'Held for an online order',
        'dispatched'           => 'Sent out for an online order',
        'reservation_released' => 'Online order hold released',
        'online_return'        => 'Returned from an online order',
        'store_transfer'       => 'Moved between branches',
        'stock_adjustment'     => 'Stock adjustment',
        'picking_out'          => 'Taken out (picking)',
        'picking_return'       => 'Picking returned',
        'count_adjustment'     => 'Stock count correction',
    ];

    private const FIELD_LABELS = [
        'name'             => 'Name',
        'online_name'      => 'Online name',
        'meta_description' => 'Online description',
        'sku'              => 'SKU',
        'barcode'          => 'Main barcode',
        'brand'            => 'Brand',
        'price'            => 'Selling price',
        'cost_price'       => 'Cost price',
        'status'           => 'Status',
        'category_id'      => 'Category',
    ];

    private ?bool $manyStores = null;

    public function __construct(
        private readonly Product $product,
        private readonly bool $withCost,
        private readonly bool $halves = false,
    ) {}

    /**
     * One page of history.
     *
     * @return array{entries: list<array<string, mixed>>, next: ?string}
     */
    public function page(string $filter = 'all', ?string $before = null): array
    {
        $filter = array_key_exists($filter, self::FILTERS) ? $filter : 'all';
        $cursor = $before ? Carbon::parse($before, 'UTC') : null;

        // A page can come back empty when every row scanned was a stock-only
        // log line; keep going rather than show an empty page with "Load more".
        for ($tries = 0; $tries < 5; $tries++) {
            [$entries, $next] = $this->collect($filter, $cursor);

            if ($entries !== [] || $next === null) {
                return ['entries' => $entries, 'next' => $next?->toIso8601String()];
            }

            $cursor = $next;
        }

        return ['entries' => [], 'next' => $cursor?->toIso8601String()];
    }

    /** @return array{0: list<array<string, mixed>>, 1: ?Carbon} */
    private function collect(string $filter, ?Carbon $before): array
    {
        $sources = [];

        if (in_array($filter, ['all', 'in', 'out', 'corrections'], true)) {
            $sources[] = $this->ledger($filter, $before);
        }

        if (in_array($filter, ['all', 'edits', 'barcodes'], true)) {
            $sources[] = $this->activity($filter, $before);
        }

        if (in_array($filter, ['all', 'barcodes'], true)) {
            $sources[] = $this->earlierBarcodes($before);
        }

        // The newest point some unfinished source has not read past yet.
        $floor = collect($sources)->pluck('floor')->filter()->max();

        $entries = collect($sources)
            ->flatMap(fn (array $s) => $s['entries'])
            ->filter(fn (array $e) => $floor === null || $e['ts'] >= $floor->getTimestamp())
            ->sort(fn (array $a, array $b) => [$b['ts'], $b['key']] <=> [$a['ts'], $a['key']])
            ->values();

        $next = $floor;

        if ($entries->count() > self::PAGE) {
            $cut = $entries[self::PAGE - 1]['ts'];
            $entries = $entries->filter(fn (array $e) => $e['ts'] >= $cut)->values();
            $next = Carbon::createFromTimestamp($cut, 'UTC');
        }

        return [$entries->all(), $next];
    }

    // ── Stock movements ─────────────────────────────────────────────────

    /** @return array{entries: list<array<string, mixed>>, floor: ?Carbon} */
    private function ledger(string $filter, ?Carbon $before): array
    {
        $when = 'COALESCE(occurred_at, created_at)';

        $rows = InventoryLedger::query()
            ->where('product_id', $this->product->id)
            ->where('vendor_id', $this->product->vendor_id)
            ->with(['user:id,name', 'store:id,name'])
            ->select('inventory_ledgers.*')
            ->selectRaw("{$when} as happened_at")
            ->when($before, fn ($q) => $q->whereRaw("{$when} < ?", [$before->format('Y-m-d H:i:s')]))
            ->when($filter === 'in', fn ($q) => $q->where('quantity_change', '>', 0)
                ->whereNotIn('transaction_type', [...self::CORRECTION_TYPES, ...InventoryLedger::RESERVATION_ONLY_TYPES]))
            ->when($filter === 'out', fn ($q) => $q->where('quantity_change', '<', 0)
                ->whereNotIn('transaction_type', [...self::CORRECTION_TYPES, ...InventoryLedger::RESERVATION_ONLY_TYPES]))
            ->when($filter === 'corrections', fn ($q) => $q->whereIn('transaction_type', self::CORRECTION_TYPES))
            ->orderByRaw("{$when} DESC")
            ->orderByDesc('id')
            ->limit(self::PAGE)
            ->get();

        $entries = $rows->map(function (InventoryLedger $row): array {
            $at = Carbon::parse($row->happened_at, 'UTC');
            $qty = $row->quantity_change;
            $type = (string) $row->transaction_type;

            $kind = match (true) {
                in_array($type, self::CORRECTION_TYPES, true)                      => 'correction',
                in_array($type, InventoryLedger::RESERVATION_ONLY_TYPES, true)     => 'hold',
                $qty > 0                                                           => 'in',
                default                                                            => 'out',
            };

            $title = self::LEDGER_LABELS[$type] ?? ucfirst(str_replace('_', ' ', $type));

            if ($type === 'store_transfer') {
                $title = $qty > 0 ? 'Moved in from another branch' : 'Moved out to another branch';
            }

            $details = array_values(array_filter([
                $row->reason_code ? 'Reason: ' . ucfirst(str_replace('_', ' ', (string) $row->reason_code)) : null,
                $row->description,
            ]));

            return [
                'key'       => 'l' . $row->id,
                'ts'        => $at->getTimestamp(),
                'at'        => $at,
                'kind'      => $kind,
                'title'     => $title,
                'qty'       => $qty == 0 ? '0' : ($qty > 0 ? '+' : '−') . Quantity::format(abs($qty), $this->halves),
                'changes'   => [],
                'details'   => $details,
                'reference' => $row->reference,
                'who'       => $row->user?->name,
                'store'     => $this->manyStores() ? $row->store?->name : null,
            ];
        })->all();

        return ['entries' => $entries, 'floor' => $this->floorOf($rows->count(), $entries)];
    }

    // ── The product's own edits, barcodes and units ─────────────────────

    /** @return array{entries: list<array<string, mixed>>, floor: ?Carbon} */
    private function activity(string $filter, ?Carbon $before): array
    {
        $chunk = 100;
        $entries = [];
        $floor = null;
        $cursor = $before;

        for ($round = 0; $round < 5; $round++) {
            $rows = $this->activityQuery()
                ->with('causer')
                ->when($cursor, fn ($q) => $q->where('created_at', '<', $cursor->format('Y-m-d H:i:s')))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($chunk)
                ->get();

            foreach ($rows as $row) {
                $entry = $this->activityEntry($row);

                if ($entry && $this->wanted($entry, $filter)) {
                    $entries[] = $entry;
                }
            }

            if ($rows->count() < $chunk) {
                $floor = null;

                break;
            }

            $cursor = Carbon::parse($rows->last()->created_at, 'UTC');
            $floor = $cursor;

            if (count($entries) >= self::PAGE) {
                break;
            }
        }

        return ['entries' => $entries, 'floor' => $floor];
    }

    private function activityQuery()
    {
        return VendorActivity::query()
            ->where('subject_type', $this->product->getMorphClass())
            ->where('subject_id', $this->product->id);
    }

    private function wanted(array $entry, string $filter): bool
    {
        return match ($filter) {
            'edits'    => $entry['kind'] === 'edit',
            // An edit that also changed the main barcode belongs here too.
            'barcodes' => $entry['kind'] === 'barcode'
                || collect($entry['changes'])->contains(fn (array $c) => $c[0] === self::FIELD_LABELS['barcode']),
            default    => true,
        };
    }

    /** @return array<string, mixed>|null */
    private function activityEntry(VendorActivity $row): ?array
    {
        $at = Carbon::parse($row->created_at, 'UTC');
        $props = collect($row->properties ?? []);
        $event = (string) $row->event;

        $base = [
            'key'       => 'a' . $row->id,
            'ts'        => $at->getTimestamp(),
            'at'        => $at,
            'qty'       => null,
            'changes'   => [],
            'details'   => [],
            'reference' => null,
            'who'       => $row->causer?->name,
            'store'     => null,
        ];

        if (in_array($event, ProductActivityLog::BARCODE_EVENTS, true)) {
            $unit = $props->get('unit') ? 'for ' . $props->get('unit') : null;
            $changed = $event === 'barcode_changed';

            return array_merge($base, [
                'kind'    => 'barcode',
                'title'   => $row->description,
                'changes' => $changed ? [['Barcode', (string) $props->get('old_barcode'), (string) $props->get('barcode')]] : [],
                'details' => array_values(array_filter($changed ? [$unit] : [$props->get('barcode'), $unit])),
            ]);
        }

        if (in_array($event, ProductActivityLog::UNIT_EVENTS, true)) {
            $changes = collect($props->get('changes', []))
                ->map(fn ($pair, $field) => [
                    match ($field) {
                        'name'              => 'Name',
                        'conversion_factor' => 'Holds',
                        'is_active'         => 'On sale',
                        default             => ucfirst((string) $field),
                    },
                    $this->unitValue($field, $pair[0] ?? null),
                    $this->unitValue($field, $pair[1] ?? null),
                ])
                ->values()
                ->all();

            return array_merge($base, [
                'kind'    => 'barcode',
                'title'   => $row->description,
                'changes' => $changes,
                'details' => [$props->get('unit') . ' (holds ' . (int) $props->get('conversion_factor') . ')'],
            ]);
        }

        $new = (array) $props->get('attributes', []);
        $old = (array) $props->get('old', []);

        if ($event === 'created') {
            $details = [];

            foreach (['price', 'cost_price', 'sku', 'barcode'] as $field) {
                if (! array_key_exists($field, $new) || blank($new[$field])) {
                    continue;
                }

                if ($field === 'cost_price' && ! $this->withCost) {
                    continue;
                }

                $details[] = self::FIELD_LABELS[$field] . ': ' . $this->fieldValue($field, $new[$field]);
            }

            return array_merge($base, [
                'kind'    => 'edit',
                'title'   => 'Product created' . (filled($new['name'] ?? null) ? ' as "' . $new['name'] . '"' : ''),
                'details' => $details,
            ]);
        }

        if ($event === 'deleted' || $event === 'restored') {
            return array_merge($base, ['kind' => 'edit', 'title' => $event === 'deleted' ? 'Product deleted' : 'Product restored']);
        }

        if ($event === 'updated') {
            $changes = [];
            $fields = [];

            foreach ($new as $field => $value) {
                if (! isset(self::FIELD_LABELS[$field])) {
                    continue;
                }

                if ($field === 'cost_price' && ! $this->withCost) {
                    continue;
                }

                $before = $old[$field] ?? null;

                if ((string) $before === (string) $value) {
                    continue;
                }

                $fields[] = $field;
                $changes[] = [self::FIELD_LABELS[$field], $this->fieldValue($field, $before), $this->fieldValue($field, $value)];
            }

            if ($changes === []) {
                return null;
            }

            $onlyBarcode = $fields === ['barcode'];

            return array_merge($base, [
                'kind'    => $onlyBarcode ? 'barcode' : 'edit',
                'title'   => $onlyBarcode ? 'Main barcode changed' : (count($changes) === 1 ? $changes[0][0] . ' changed' : 'Product edited'),
                'changes' => $changes,
            ]);
        }

        // Anything else written about the product, such as its photos.
        if (blank($row->description)) {
            return null;
        }

        return array_merge($base, ['kind' => 'edit', 'title' => $row->description]);
    }

    private function unitValue(string $field, mixed $value): string
    {
        return match ($field) {
            'is_active'         => $value ? 'Yes' : 'No',
            'conversion_factor' => (string) (int) $value,
            default             => (string) ($value ?? '—'),
        };
    }

    private function fieldValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($field) {
            'price', 'cost_price' => $this->money($value),
            'status'              => ucfirst((string) $value),
            'category_id'         => $this->categoryName((int) $value),
            'meta_description'    => mb_strimwidth((string) $value, 0, 80, '…'),
            default               => (string) $value,
        };
    }

    /** @var array<int, string> */
    private array $categoryNames = [];

    private function categoryName(int $id): string
    {
        return $this->categoryNames[$id] ??= (string) (Category::whereKey($id)->value('name') ?? "#{$id}");
    }

    // ── Barcodes from before they were logged ───────────────────────────

    /** @return array{entries: list<array<string, mixed>>, floor: ?Carbon} */
    private function earlierBarcodes(?Carbon $before): array
    {
        $logged = $this->activityQuery()
            ->whereIn('event', ProductActivityLog::BARCODE_EVENTS)
            ->get(['properties'])
            ->map(fn ($a) => (int) data_get($a->properties, 'barcode_id'))
            ->filter()
            ->all();

        // The main barcode is on the log as the product's own field once
        // products.barcode was logged; its mirror row would say it twice.
        $mainOnLog = $this->activityQuery()
            ->whereIn('event', ['created', 'updated'])
            ->where('properties', 'like', '%"barcode"%')
            ->get(['properties'])
            ->map(fn ($a) => (string) data_get($a->properties, 'attributes.barcode'))
            ->filter()
            ->all();

        $main = trim((string) $this->product->barcode);

        $rows = ProductBarcode::query()
            ->where('product_id', $this->product->id)
            ->whereNotIn('id', $logged ?: [0])
            ->with('productUnit:id,name')
            ->when($before, fn ($q) => $q->where('created_at', '<', $before->format('Y-m-d H:i:s')))
            ->get();

        $entries = $rows
            ->reject(fn (ProductBarcode $b) => $b->product_unit_id === null && in_array($b->barcode, $mainOnLog, true))
            ->map(function (ProductBarcode $b) use ($main): array {
                $at = Carbon::parse($b->created_at, 'UTC');
                $isMain = $b->product_unit_id === null && $b->barcode === $main;

                return [
                    'key'       => 'b' . $b->id,
                    'ts'        => $at->getTimestamp(),
                    'at'        => $at,
                    'kind'      => 'barcode',
                    'title'     => $isMain ? 'Main barcode set' : 'Barcode added',
                    'qty'       => null,
                    'changes'   => [],
                    'details'   => array_values(array_filter([
                        $b->barcode,
                        $b->productUnit ? 'for ' . $b->productUnit->name : null,
                    ])),
                    'reference' => null,
                    'who'       => null,
                    'store'     => null,
                ];
            })
            ->values()
            ->all();

        return ['entries' => $entries, 'floor' => null];
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function floorOf(int $count, array $entries): ?Carbon
    {
        if ($count < self::PAGE || $entries === []) {
            return null;
        }

        return end($entries)['at'];
    }

    private function manyStores(): bool
    {
        return $this->manyStores ??= \App\Models\Store::where('vendor_id', $this->product->vendor_id)->count() > 1;
    }

    private function money(mixed $value): string
    {
        return $value === null || $value === '' ? '—' : '₦' . number_format((float) $value, 2);
    }
}

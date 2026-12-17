<?php

namespace App\Http\Controllers\StockTake;

use App\Http\Controllers\Controller;
use App\Models\Aisle;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\StockTake;
use App\Models\StockTakeTask;
use App\Models\StockTakeUnknownItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\StockTake\StockTakeAccess;
use App\Services\StockTake\StockTakeBoard;
use App\Services\StockTake\StockTakeCounters;
use App\Services\StockTake\StockTakeDevice;
use App\Services\StockTake\StockTakePlanner;
use App\Services\StockTake\StockTakeScope;
use App\Services\StockTake\StockTakeSpotCheck;
use App\Services\StockTake\UnknownItemMatcher;
use App\Support\Visibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The rest of running a stock take in the app (step 2): count tasks and
 * counters, what is not counted yet, barcodes not in the system, spot-checks,
 * finishing, and carrying the leftovers into a new one.
 *
 * The same services as the classic page do the work, with the same rules;
 * this only puts them behind the app.
 */
class StockTakeManagerWorkController extends Controller
{
    // ── Tasks and counters ───────────────────────────────────────────────

    /** The tasks, and what a new one can be made of: aisles and people. */
    public function tasks(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);

        return response()->json($this->taskData($request, $st));
    }

    public function warnings(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $ids = array_map('intval', (array) $request->input('aisle_ids', []));

        return response()->json(['warnings' => StockTakeScope::sameDayWarnings($st, $ids)]);
    }

    public function assign(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $data = $request->validate([
            'quick'       => ['boolean'],
            'aisle_ids'   => ['array'],
            'aisle_ids.*' => ['integer'],
            'assigned_to' => ['required', 'integer'],
            'due_date'    => ['nullable', 'date'],
        ]);
        $who = User::query()->findOrFail($data['assigned_to']);
        $planner = app(StockTakePlanner::class);

        if (! empty($data['quick'])) {
            $planner->assignQuickCount($request->user(), $st, $who, $data['due_date'] ?? null);
            $message = "Quick count given to {$who->name}";
        } else {
            $planner->assignCount($request->user(), $st, array_map('intval', $data['aisle_ids'] ?? []), $who, $data['due_date'] ?? null);
            $message = "Count task given to {$who->name}";
        }

        return $this->withTasks($request, $st, $message);
    }

    public function cancelTask(Request $request, Vendor $vendor, int $stockTake, int $task): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        app(StockTakePlanner::class)->cancelTask($request->user(), $this->task($st, $task));

        return $this->withTasks($request, $st, 'Task cancelled');
    }

    public function releasePhone(Request $request, Vendor $vendor, int $stockTake, int $task): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        app(StockTakeDevice::class)->release($request->user(), $this->task($st, $task), $request->boolean('accept_loss'));

        return $this->withTasks($request, $st, 'Released: the task can be opened on another phone');
    }

    /** A new counter, there and then: their six-digit code and where to sign in. */
    public function addCounter(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $name = (string) $request->validate(['name' => ['required', 'string', 'max:80']])['name'];
        $counters = app(StockTakeCounters::class);

        $made = $counters->add($request->user(), $vendor, $name, null, [(int) $st->store_id]);

        return response()->json([
            'person'  => ['id' => (int) $made['counter']->user_id, 'name' => $made['counter']->name, 'isCounter' => true],
            'code'    => $made['code'],
            // Their branch's QR page (Phase 5).
            'joinUrl' => $counters->storeJoinUrl($st->store),
            'people'  => $this->people($st),
        ]);
    }

    public function spotCheck(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $data = $request->validate([
            'assigned_to' => ['required', 'integer'],
            'percent'     => ['required', 'integer', 'min:1', 'max:100'],
            'due_date'    => ['nullable', 'date'],
        ]);
        $who = User::query()->findOrFail($data['assigned_to']);

        app(StockTakeSpotCheck::class)->send($request->user(), $st, $who, $data['due_date'] ?? null, (int) $data['percent']);

        return $this->withTasks($request, $st, "Spot-check sent to {$who->name}");
    }

    // ── Not counted ──────────────────────────────────────────────────────

    /** What is in scope and nobody has counted: where it sits, what the books say. */
    public function notCounted(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $ids = StockTakeScope::uncounted($st)->values()->all();
        $money = Visibility::cost($request->user(), $vendor);

        $products = Product::query()->whereIn('id', $ids ?: [0])->get(['id', 'name', 'sku', 'cost_price']);
        $stock = ProductStoreStock::query()->where('store_id', $st->store_id)->whereIn('product_id', $ids ?: [0])->pluck('quantity', 'product_id');
        $aisles = DB::table('aisle_products')
            ->join('aisles', 'aisles.id', '=', 'aisle_products.aisle_id')
            ->whereIn('aisle_products.product_id', $ids ?: [0])
            ->where('aisles.store_id', $st->store_id)
            ->where('aisles.is_active', true)
            ->where('aisles.is_quick', false)
            ->orderBy('aisles.sort_order')
            ->get(['aisle_products.product_id', 'aisles.id', 'aisles.code', 'aisles.name'])
            ->groupBy('product_id');

        return response()->json([
            'products' => $products->map(function (Product $p) use ($stock, $aisles, $money) {
                $books = (float) ($stock[$p->id] ?? 0);

                return [
                    'id'     => (int) $p->id,
                    'name'   => $p->name,
                    'sku'    => $p->sku,
                    'books'  => $books,
                    'value'  => $money && $p->cost_price !== null ? round($books * (float) $p->cost_price, 2) : null,
                    'aisles' => ($aisles[$p->id] ?? collect())->map(fn ($a) => ['id' => (int) $a->id, 'label' => trim(($a->code ? $a->code . ' · ' : '') . $a->name)])->values(),
                ];
            })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
        ]);
    }

    // ── Not in the system ────────────────────────────────────────────────

    public function unknown(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);

        return response()->json(['items' => $this->unknownItems($st)]);
    }

    /** The likeliest products for what the counter wrote, or what was typed. */
    public function matches(Request $request, Vendor $vendor, int $stockTake, int $item): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $it = $this->item($st, $item);
        $term = trim((string) $request->query('q', ''));
        $matcher = app(UnknownItemMatcher::class);

        return response()->json(['products' => $term === '' ? $matcher->likely($it) : $matcher->search($it, $term)]);
    }

    public function link(Request $request, Vendor $vendor, int $stockTake, int $item): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $data = $request->validate(['product_id' => ['required', 'integer'], 'as_main' => ['boolean']]);
        $product = Product::query()->where('vendor_id', $vendor->id)->findOrFail($data['product_id']);

        app(StockTakePlanner::class)->linkUnknown($request->user(), $this->item($st, $item), $product, (bool) ($data['as_main'] ?? false));

        return $this->withUnknown($request, $st, ($data['as_main'] ?? false) ? 'Linked as the main barcode' : 'Barcode linked');
    }

    public function create(Request $request, Vendor $vendor, int $stockTake, int $item): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $data = $request->validate([
            'name'      => ['required', 'string', 'max:255'],
            'price'     => ['required', 'numeric', 'min:0'],
            'base_unit' => ['nullable', 'string', 'max:32'],
        ]);

        app(StockTakePlanner::class)->createFromUnknown($request->user(), $this->item($st, $item), $data);

        return $this->withUnknown($request, $st, 'Product created and put on its aisle');
    }

    public function ignore(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $ids = array_map('intval', $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids']);
        $planner = app(StockTakePlanner::class);
        $done = 0;

        foreach ($ids as $id) {
            $it = StockTakeUnknownItem::query()->where('vendor_id', $st->vendor_id)->where('store_id', $st->store_id)->open()->find($id);
            if ($it) {
                $planner->ignoreUnknown($request->user(), $it);
                $done++;
            }
        }

        return $this->withUnknown($request, $st, "{$done} set aside");
    }

    // ── Finishing ────────────────────────────────────────────────────────

    public function finish(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        app(StockTakePlanner::class)->close($request->user(), $st);

        return response()->json([
            'notice'   => ['ok' => true, 'message' => 'Stock take finished', 'detail' => null],
            'overview' => StockTakeBoard::for($request->user())->overview($st->fresh()),
        ]);
    }

    /** A new stock take that counts only what this one left uncounted. */
    public function carryOver(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $data = $request->validate([
            'name'       => ['required', 'string', 'max:120'],
            'start_date' => ['required', 'date'],
            'end_date'   => ['required', 'date', 'after_or_equal:start_date'],
        ]);

        $next = app(StockTakePlanner::class)->carryOver($request->user(), $st, $data + [
            'variance_threshold_percent' => $st->variance_threshold_percent,
            'variance_threshold_value'   => $st->variance_threshold_value,
        ]);

        return response()->json(['url' => url("/stock-take/{$vendor->slug}/manage/{$next->id}")]);
    }

    /**
     * What one task has recorded so far, newest first: what reached the
     * server from the phone, handed in or not. Counts still waiting on the
     * phone for signal are not here yet (the task says how many).
     */
    public function taskEntries(Request $request, Vendor $vendor, int $stockTake, int $task): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $found = $this->task($st, $task);

        $rows = DB::table('stock_take_entries as e')
            ->join('products as p', 'p.id', '=', 'e.product_id')
            ->leftJoin('aisles as a', 'a.id', '=', 'e.aisle_id')
            ->where('e.stock_take_task_id', $found->id)
            ->orderByDesc('e.counted_at')
            ->orderByDesc('e.id')
            ->get([
                'e.id', 'e.product_id', 'e.counted_qty_base', 'e.damaged_qty_base', 'e.expired_qty_base',
                'e.entry_breakdown', 'e.counted_at', 'e.is_not_on_shelf',
                'p.name', 'p.sku', 'p.base_unit', 'a.code as aisle_code', 'a.name as aisle_name', 'a.is_quick',
            ])
            ->map(function ($e) {
                $lines = collect(is_string($e->entry_breakdown) ? (json_decode($e->entry_breakdown, true) ?? []) : [])
                    ->filter(fn ($l) => isset($l['qty'], $l['unit']) && (float) $l['qty'] != 0.0)
                    ->map(fn ($l) => \App\Support\Quantity::format($l['qty']) . ' ' . $l['unit']);

                return [
                    'id'        => (int) $e->id,
                    'productId' => (int) $e->product_id,
                    'product'   => $e->name,
                    'sku'       => $e->sku,
                    'aisle'     => $e->is_quick ? null : ($e->aisle_code ? "{$e->aisle_code} · {$e->aisle_name}" : $e->aisle_name),
                    'counted'   => (float) $e->counted_qty_base,
                    'unit'      => strtolower($e->base_unit ?: 'piece'),
                    'breakdown' => $lines->count() > 1 ? $lines->implode(' + ') : null,
                    'damaged'   => (float) $e->damaged_qty_base,
                    'expired'   => (float) $e->expired_qty_base,
                    'notOnShelf' => (bool) $e->is_not_on_shelf,
                    'countedAt' => \Illuminate\Support\Carbon::parse($e->counted_at, 'UTC')->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'entries' => $rows,
            'pending' => (int) ($found->device_pending ?? 0),
        ]);
    }

    // ── Shared ───────────────────────────────────────────────────────────

    private function taskData(Request $request, StockTake $st): array
    {
        $held = StockTakeScope::aisleHolders($st);

        $found = $st->tasks()
            ->with(['assignee:id,name', 'aisles'])
            ->withCount('products')
            ->orderByRaw("case when status in ('assigned', 'in_progress') then 0 else 1 end")
            ->orderByDesc('created_at')
            ->get();

        // What has reached the server so far, task by task: the phone sends
        // counts up as they are made, long before the task is handed in.
        $progress = DB::table('stock_take_entries')
            ->whereIn('stock_take_task_id', $found->pluck('id'))
            ->groupBy('stock_take_task_id')
            ->selectRaw('stock_take_task_id, count(distinct product_id) as products, max(counted_at) as last_at')
            ->get()
            ->keyBy('stock_take_task_id');

        $tasks = $found
            ->map(fn (StockTakeTask $t) => [
                'id'        => (int) $t->id,
                'type'      => $t->type,
                'status'    => $t->status,
                'isOpen'    => $t->isOpen(),
                'assignee'  => $t->assignee?->name ?? 'Anyone at the branch',
                'covers'    => $t->aisles->isNotEmpty()
                    ? $t->aisles->sortBy('sort_order')->map(fn (Aisle $a) => $a->is_quick ? 'Quick count (any aisle)' : $a->label())->implode(', ')
                    : "{$t->products_count} products",
                'dueDate'   => $t->due_date?->toDateString(),
                'overdue'   => $t->isOpen() && $t->due_date !== null && $t->due_date->isBefore(today()),
                'submittedAt' => $t->submitted_at?->toIso8601String(),
                'recorded'  => (int) ($progress[$t->id]->products ?? 0),
                'lastAt'    => isset($progress[$t->id]->last_at)
                    ? \Illuminate\Support\Carbon::parse($progress[$t->id]->last_at, 'UTC')->toIso8601String()
                    : null,
                'toCount'   => $t->isRecount() ? (int) $t->products_count : null,
                'phone'     => $t->device_id === null ? null : [
                    'label'    => $t->device_label ?? 'A phone',
                    'seen'     => $t->device_seen_at?->diffForHumans(),
                    'pending'  => (int) $t->device_pending,
                ],
            ])
            ->values();

        $aisles = Aisle::query()
            ->where('vendor_id', $st->vendor_id)
            ->where('store_id', $st->store_id)
            ->active()
            ->ordered()
            ->listed()
            ->withCount('products')
            ->get()
            ->map(fn (Aisle $a) => [
                'id'       => (int) $a->id,
                'label'    => $a->label(),
                'products' => (int) $a->products_count,
                'heldBy'   => $held[$a->id] ?? null,
            ])
            ->values();

        return [
            'tasks'      => $tasks,
            'aisles'     => $aisles,
            'people'     => $this->people($st),
            'canCounters' => StockTakeAccess::canManageCounters($request->user(), (int) $st->vendor_id, (int) $st->store_id),
            'spotCheck'  => $st->isOpen() ? app(StockTakeSpotCheck::class)->candidates($st)->count() : 0,
            'spotDefault' => StockTakeSpotCheck::DEFAULT_PERCENT,
            'countersUrl' => url("/plug/{$st->vendor?->slug}/counters"),
        ];
    }

    /** Who may count at this branch, counters marked. */
    private function people(StockTake $st): array
    {
        $vendor = $st->vendor;

        return $vendor->users()->get()
            ->push(User::find($vendor->user_id))
            ->filter()
            ->unique('id')
            ->filter(fn (User $u) => StockTakeAccess::canPerform($u, $vendor->id, (int) $st->store_id))
            ->sortBy('name')
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => $u->name, 'isCounter' => $u->isCounter()])
            ->values()
            ->all();
    }

    private function unknownItems(StockTake $st): array
    {
        return StockTakeUnknownItem::query()
            ->where('vendor_id', $st->vendor_id)
            ->where('store_id', $st->store_id)
            ->open()
            ->with(['aisle', 'creator:id,name'])
            ->latest()
            ->get()
            ->map(fn (StockTakeUnknownItem $i) => [
                'id'      => (int) $i->id,
                'name'    => $i->name_entered,
                'barcode' => $i->barcode,
                'photo'   => $i->photo_path ? Storage::disk('public')->url($i->photo_path) : null,
                'aisle'   => $i->aisle?->name,
                'by'      => $i->creator?->name,
                'at'      => $i->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    private function withTasks(Request $request, StockTake $st, string $message): JsonResponse
    {
        return response()->json([
            'notice'   => ['ok' => true, 'message' => $message, 'detail' => null],
            'overview' => StockTakeBoard::for($request->user())->overview($st->fresh()),
            ...$this->taskData($request, $st->fresh()),
        ]);
    }

    private function withUnknown(Request $request, StockTake $st, string $message): JsonResponse
    {
        return response()->json([
            'notice'   => ['ok' => true, 'message' => $message, 'detail' => null],
            'overview' => StockTakeBoard::for($request->user())->overview($st->fresh()),
            'items'    => $this->unknownItems($st),
        ]);
    }

    private function stockTake(Request $request, Vendor $vendor, int $id): StockTake
    {
        $st = StockTake::query()->where('vendor_id', $vendor->id)->with(['store', 'vendor'])->findOrFail($id);

        abort_unless(StockTakeAccess::canManage($request->user(), (int) $vendor->id, (int) $st->store_id), 403, 'You do not run stock takes at this branch.');

        return $st;
    }

    private function task(StockTake $st, int $id): StockTakeTask
    {
        return StockTakeTask::query()->where('stock_take_id', $st->id)->findOrFail($id);
    }

    private function item(StockTake $st, int $id): StockTakeUnknownItem
    {
        return StockTakeUnknownItem::query()
            ->where('vendor_id', $st->vendor_id)
            ->where('store_id', $st->store_id)
            ->open()
            ->findOrFail($id);
    }
}

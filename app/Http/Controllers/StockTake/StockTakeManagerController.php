<?php

namespace App\Http\Controllers\StockTake;

use App\Http\Controllers\Controller;
use App\Models\StockTake;
use App\Models\StockTakeResult;
use App\Models\User;
use App\Models\Vendor;
use App\Services\StockTake\StockTakeAccess;
use App\Services\StockTake\StockTakeApprover;
use App\Services\StockTake\StockTakeBoard;
use App\Services\StockTake\StockTakeStory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The Stock Take app for managers: results and approval as one screen that
 * loads in one go (list + side panel on a laptop, one card at a time on a
 * phone), instead of a long page of separately loading parts.
 *
 * Every decision goes through the same StockTakeApprover as the classic page,
 * with the same rules; each answer carries the rows it changed and fresh
 * header figures, so the app never has to load everything again.
 */
class StockTakeManagerController extends Controller
{
    public function show(Request $request, Vendor $vendor, int $stockTake)
    {
        $st = $this->stockTake($request, $vendor, $stockTake);

        return view('stock-take.manager', [
            'config' => [
                'vendorSlug' => $vendor->slug,
                'vendorName' => $vendor->name,
                'userName'   => $request->user()->name,
                'stockTake'  => ['id' => $st->id, 'reference' => $st->reference, 'name' => $st->name],
                'apiBase'    => url("/stock-take/{$vendor->slug}/api/manage/{$st->id}"),
                'listUrl'    => url("/plug/{$vendor->slug}/stock-takes"),
                'classicUrl' => url("/plug/{$vendor->slug}/stock-takes/{$st->id}"),
                'panelUrl'   => url("/plug/{$vendor->slug}"),
            ],
        ]);
    }

    /** The whole screen's data in one answer. */
    public function board(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $board = StockTakeBoard::for($request->user());

        return response()->json([
            'overview' => $board->overview($st),
            'rows'     => $board->rows($st),
        ]);
    }

    /** What happened behind one count, drawn as on the classic page. */
    public function story(Request $request, Vendor $vendor, int $stockTake, int $result): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $r = $this->result($st, $result);

        return response()->json([
            'html' => view('filament.vendor.stock-take.count-story', ['s' => app(StockTakeStory::class)->for($r)])->render(),
        ]);
    }

    public function approve(Request $request, Vendor $vendor, int $stockTake, int $result): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $r = $this->result($st, $result);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:1000']])['note'] ?? null;

        if (StockTakeAccess::needsOverrideNote($request->user(), $r) && blank($note)) {
            throw ValidationException::withMessages(['note' => 'You counted this yourself. Say why you are deciding it.']);
        }

        return $this->decided($request, $st, [$r], fn () => app(StockTakeApprover::class)->approve($request->user(), $r, $note), 'Approved — stock corrected');
    }

    public function reject(Request $request, Vendor $vendor, int $stockTake, int $result): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $r = $this->result($st, $result);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:1000']])['note'] ?? null;

        if (StockTakeAccess::needsOverrideNote($request->user(), $r) && blank($note)) {
            throw ValidationException::withMessages(['note' => 'You counted this yourself. Say why you are deciding it.']);
        }

        return $this->decided($request, $st, [$r], fn () => app(StockTakeApprover::class)->reject($request->user(), $r, $note), 'Rejected — stock left as it is');
    }

    public function recheck(Request $request, Vendor $vendor, int $stockTake, int $result): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $r = $this->result($st, $result);

        return $this->decided($request, $st, [$r], fn () => app(StockTakeApprover::class)->recheck($request->user(), $r), 'Re-checked');
    }

    /** Approve or reject the ticked ones together, each by its own rules. */
    public function decideMany(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $data = $request->validate([
            'ids'     => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*'   => ['integer'],
            'approve' => ['required', 'boolean'],
        ]);
        $results = $this->results($st, $data['ids']);

        $done = app(StockTakeApprover::class)->decideMany($request->user(), $results, (bool) $data['approve']);
        $verb = $data['approve'] ? 'approved' : 'rejected';

        return $this->fresh($request, $st, $results, [
            'message' => "{$done['done']} {$verb}",
            'detail'  => $done['left'] > 0 ? "{$done['left']} left: counted by you, for the owner to decide, or no longer waiting." : null,
            'ok'      => $done['done'] > 0,
        ]);
    }

    /** Approve every waiting result within the thresholds. */
    public function approveUnflagged(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $ids = StockTakeResult::query()->where('stock_take_id', $st->id)->pending()->where('needs_recount', false)->pluck('id')->all();

        $done = app(StockTakeApprover::class)->approveAllUnflagged($request->user(), $st->id);

        return $this->fresh($request, $st, $this->results($st, $ids), [
            'message' => "{$done['approved']} approved",
            'detail'  => $done['left'] > 0 ? "{$done['left']} left: counted by you, or for the owner to decide." : null,
            'ok'      => $done['approved'] > 0,
        ]);
    }

    /** Who may recount these: anyone who may count here, and counted none of them. */
    public function recountPeople(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $results = $this->results($st, array_map('intval', (array) $request->query('ids', [])));

        $people = $vendor->users()->get()
            ->push(User::find($vendor->user_id))
            ->filter()
            ->unique('id')
            ->filter(fn (User $u) => StockTakeAccess::canPerform($u, $vendor->id, (int) $st->store_id))
            ->reject(fn (User $u) => $results->contains(fn (StockTakeResult $r) => StockTakeAccess::countedBy($u, $r)))
            ->sortBy('name')
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => $u->name])
            ->values();

        return response()->json(['people' => $people]);
    }

    public function recount(Request $request, Vendor $vendor, int $stockTake): JsonResponse
    {
        $st = $this->stockTake($request, $vendor, $stockTake);
        $data = $request->validate([
            'ids'         => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*'       => ['integer'],
            'assigned_to' => ['required', 'integer'],
            'due_date'    => ['nullable', 'date'],
        ]);
        $results = $this->results($st, $data['ids']);
        $assignee = User::query()->findOrFail($data['assigned_to']);

        return $this->decided(
            $request,
            $st,
            $results->all(),
            fn () => app(StockTakeApprover::class)->sendToRecount($request->user(), $results, $assignee, $data['due_date'] ?? null),
            $results->count() === 1 ? "Sent to {$assignee->name} to recount" : "{$results->count()} sent to {$assignee->name} to recount",
        );
    }

    /**
     * Runs a decision; answers with the rows it touched (and their recount
     * pairs) as they are now, the header figures, and what to tell the person.
     *
     * @param  array<int, StockTakeResult>  $results
     */
    private function decided(Request $request, StockTake $st, array $results, callable $call, string $success): JsonResponse
    {
        try {
            $call();
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Not allowed.'], 403);
        }

        return $this->fresh($request, $st, collect($results), ['message' => $success, 'detail' => null, 'ok' => true]);
    }

    /** @param  Collection<int, StockTakeResult>  $results */
    private function fresh(Request $request, StockTake $st, Collection $results, array $notice): JsonResponse
    {
        // The other of a recount pair changes with it, and a recount sends
        // new rows: everything linked to what was touched comes back.
        $ids = $results->flatMap(fn (StockTakeResult $r) => [$r->id, $r->recount_of_id])
            ->merge(StockTakeResult::query()->where('stock_take_id', $st->id)->whereIn('recount_of_id', $results->pluck('id'))->pluck('id'))
            ->filter()
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $board = StockTakeBoard::for($request->user());

        return response()->json([
            'notice'   => $notice,
            'overview' => $board->overview($st->fresh()),
            'rows'     => $board->rows($st, $ids),
        ]);
    }

    /** This shop's stock take, at a branch this person may run stock takes for. */
    private function stockTake(Request $request, Vendor $vendor, int $id): StockTake
    {
        $st = StockTake::query()->where('vendor_id', $vendor->id)->with(['store', 'vendor'])->findOrFail($id);

        abort_unless(StockTakeAccess::canManage($request->user(), (int) $vendor->id, (int) $st->store_id), 403, 'You do not run stock takes at this branch.');

        return $st;
    }

    private function result(StockTake $st, int $id): StockTakeResult
    {
        return StockTakeResult::query()->where('stock_take_id', $st->id)->findOrFail($id);
    }

    /** @return Collection<int, StockTakeResult> */
    private function results(StockTake $st, array $ids): Collection
    {
        return StockTakeResult::query()->where('stock_take_id', $st->id)->whereIn('id', $ids)->get();
    }
}

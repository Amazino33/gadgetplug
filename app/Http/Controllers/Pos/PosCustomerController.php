<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\PosCustomer;
use App\Services\Customers\CustomerStats;
use App\Services\Customers\SaleCustomer;
use App\Services\Customers\TillCustomers;
use App\Services\Pos\CustomerDebtService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PosCustomerController extends Controller
{
    public function __construct(private readonly TillCustomers $till) {}

    /**
     * What this customer currently owes.
     *
     * Read-only and informational — the till shows it so staff can judge
     * exposure before extending more credit. It is deliberately not a gate:
     * the person behind the counter knows things the balance does not.
     */
    public function outstanding(PosCustomer $customer): JsonResponse
    {
        return response()->json([
            'customer_id' => $customer->id,
            'outstanding' => app(CustomerDebtService::class)->outstanding($customer->id),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'q' => 'nullable|string',
        ]);

        $q = trim((string) $request->q);

        // A phone typed any way — +234803…, 0803 123… — is searched in the form
        // it is stored in. Digits too short to normalise still match as typed.
        $phone = PosCustomer::normalisePhone($q);
        $digits = preg_replace('/\D/', '', $q);

        $customers = CustomerStats::query((int) $request->vendor_id)
            ->where('is_active', true)
            // Grouped: an ungrouped orWhere here once returned every vendor's
            // customers whose phone matched, not just this shop's.
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('name', 'like', "%{$q}%")
                ->orWhere('email', 'like', "%{$q}%")
                ->when($digits !== '', fn ($w) => $w
                    ->orWhere('phone', 'like', "%{$digits}%")
                    ->orWhere('phone', $phone))
            ))
            ->orderByDesc('total_spent')
            ->limit(30)
            ->get()
            ->map(fn (PosCustomer $c) => [
                'id'                 => $c->id,
                'vendor_id'          => $c->vendor_id,
                'name'               => $c->name,
                'phone'              => $c->phone,
                'email'              => $c->email,
                'total_spent'        => $c->total_spent,
                'total_transactions' => $c->visits,
            ]);

        return response()->json($customers);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'name'      => 'required|string|max:100',
            'phone'     => ['nullable', 'string', 'max:20', function ($attribute, $value, $fail) {
                if ($problem = PosCustomer::phoneProblem($value)) {
                    $fail($problem);
                }
            }],
            'email'      => 'nullable|email|max:100',
            // The till's own reference for someone added on it, possibly with
            // no signal and possibly already here on the back of a sale.
            'client_ref' => 'nullable|string|max:64',
        ]);

        $vendorId = (int) $request->vendor_id;
        $created = false;

        // The same person should not become three records with three balances,
        // so the reference and then the number are looked for before anyone is
        // added. A blank number matches nobody: "where phone is null" would
        // find the first customer without one, a stranger.
        $find = fn () => SaleCustomer::match($vendorId, $request->client_ref, $request->phone);
        $customer = $find();

        if (! $customer) {
            try {
                $customer = PosCustomer::create([
                    'vendor_id'  => $vendorId,
                    'client_ref' => $request->client_ref,
                    'name'       => $request->name,
                    'email'      => $request->email,
                    'phone'      => $request->phone,
                ]);
                $created = true;
            } catch (UniqueConstraintViolationException $e) {
                // Another till, or this one's own sale, added them just now.
                $customer = $find() ?? throw $e;
            }
        }

        return response()->json($this->till->rows($vendorId, [$customer->id])->first(), $created ? 201 : 200);
    }

    /**
     * A correction from the till: a name spelled wrong, a number that changed.
     *
     * EnsurePosVendorAccess has already checked the customer is this shop's.
     */
    public function update(Request $request, PosCustomer $customer): JsonResponse
    {
        $data = $request->validate([
            'name'  => 'required|string|max:100',
            'phone' => ['required', 'string', 'max:20', function ($attribute, $value, $fail) use ($customer) {
                if ($problem = PosCustomer::phoneProblem($value)) {
                    return $fail($problem);
                }

                $other = PosCustomer::findByPhone((int) $customer->vendor_id, $value, withTrashed: true);

                if ($other && ! $other->is($customer)) {
                    $fail("That number belongs to {$other->name}.");
                }
            }],
            'email' => 'nullable|email|max:100',
        ]);

        $before = $customer->only(['name', 'phone', 'email']);
        $customer->update(['name' => $data['name'], 'phone' => $data['phone'], 'email' => $data['email'] ?? null]);
        $after = $customer->only(['name', 'phone', 'email']);

        if ($before !== $after) {
            activity()->causedBy($request->user())
                ->performedOn($customer)
                ->withProperties(['old' => $before, 'attributes' => $after])
                // What puts it in this shop's Activity Log.
                ->tap(fn ($activity) => $activity->vendor_id = $customer->vendor_id)
                ->log('Customer details changed at the till');
        }

        return response()->json($this->till->rows((int) $customer->vendor_id, [$customer->id])->first());
    }

    /** The most customers sent in one page. */
    private const PAGE_MAX = 500;

    /** @see PosProductController::changes(), which these mirror. */
    private const CHANGES_OVERLAP_SECONDS = 60;

    private const CHANGES_MAX = 500;

    private const CHANGES_MAX_AGE_SECONDS = 7 * 86400;

    /**
     * Every customer of the shop, a page at a time, for the till to keep.
     *
     * Paged on the id rather than by offset, so somebody added or deleted half
     * way through never makes the till skip a customer.
     */
    public function all(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'after_id'  => 'nullable|integer|min:0',
            'limit'     => 'nullable|integer|min:1|max:'.self::PAGE_MAX,
        ]);

        $limit = (int) $request->input('limit', self::PAGE_MAX);
        $rows = $this->till->page((int) $request->vendor_id, (int) $request->input('after_id', 0), $limit);

        return response()->json([
            'customers' => $rows,
            // Null when this was the last page.
            'next'      => $rows->count() === $limit ? $rows->last()['id'] : null,
        ]);
    }

    /**
     * What has changed among them since this till last asked: people added or
     * edited, and anyone whose spending or debt moved. Without `since` it
     * answers only the cursor and count, taken before a full download.
     */
    public function changes(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'since'     => 'nullable|integer|min:0',
        ]);

        // Before anything is read, so a write landing meanwhile is in the
        // next window rather than between two.
        $cursor = now()->timestamp;
        $vendorId = (int) $request->vendor_id;
        $answer = ['cursor' => $cursor, 'total' => $this->till->count($vendorId)];

        if (! $request->filled('since')) {
            return response()->json($answer);
        }

        $since = (int) $request->input('since');

        if ($cursor - $since > self::CHANGES_MAX_AGE_SECONDS) {
            return response()->json($answer + ['full' => true]);
        }

        $ids = $this->till->touchedSince($vendorId, now()->setTimestamp($since - self::CHANGES_OVERLAP_SECONDS));

        if ($ids->count() > self::CHANGES_MAX) {
            return response()->json($answer + ['full' => true]);
        }

        $changed = $this->till->rows($vendorId, $ids);

        return response()->json($answer + [
            'changed' => $changed,
            // Deleted, or hidden from tills.
            'removed' => $ids->diff($changed->pluck('id'))->values(),
        ]);
    }
}

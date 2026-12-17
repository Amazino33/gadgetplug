<?php

namespace App\Http\Controllers\StockTake;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ConfineCountingCodeSession;
use App\Models\StockTakeCounter;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\StockTake\StockTakeCodes;
use App\Services\StockTake\StockTakeCounters;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\View\View;

/**
 * Where counters come in: the page behind the shop's QR code. They pick their
 * name from the shop's counters and type their 6-digit code, and land on My
 * Tasks. No email, no password, no account to find.
 *
 * The page is only there for someone holding the QR's secret (the `k` in the
 * address) and only while Stock Take is on for the shop. Wrong codes are
 * counted per counter and per address (StockTakeCounters).
 *
 * Phase 5: each branch has its own QR (storeShow / storeJoin). It lists only
 * that branch's counters and staff with a counting code (StockTakeCodes). The
 * shop-wide QR keeps working until the owner retires it. Either way a code
 * session opens only Stock Take (ConfineCountingCodeSession).
 */
class StockTakeJoinController extends Controller
{
    public function __construct(private readonly StockTakeCounters $counters) {}

    public function show(Request $request, Vendor $vendor): View|RedirectResponse
    {
        $this->mustHoldKey($request, $vendor);

        $user = $request->user();
        if ($user && $user->isCounter() && (int) $user->counterProfile->vendor_id === (int) $vendor->id && $user->counterProfile->is_active) {
            return redirect()->route('stock-take.index', ['vendor' => $vendor->slug]);
        }

        return $this->page($vendor, $request->query('k'));
    }

    public function join(Request $request, Vendor $vendor): RedirectResponse|View
    {
        $this->mustHoldKey($request, $vendor);

        $data = $request->validate([
            'counter' => ['required', 'integer'],
            'code'    => ['required', 'digits:6'],
        ], [
            'counter.required' => 'Pick your name.',
            'code.required'    => 'Type your 6-digit code.',
            'code.digits'      => 'Your code is 6 digits.',
        ]);

        $user = $this->counters->attempt($vendor, (int) $data['counter'], $data['code']);

        $this->signIn($request, $vendor, $user, (string) $this->counters->joinUrl($vendor));

        return redirect()->route('stock-take.index', ['vendor' => $vendor->slug]);
    }

    /** One branch's QR: that branch's counters and staff only. */
    public function storeShow(Request $request, Vendor $vendor, Store $store): View|RedirectResponse
    {
        $this->mustHoldStoreKey($request, $vendor, $store);

        return view('stock-take.join', [
            'vendor' => $vendor,
            'title'  => $store->name,
            'action' => route('stock-take.store-join.attempt', ['vendor' => $vendor->slug, 'store' => $store->id, 'k' => $request->query('k')]),
            'key'    => $request->query('k'),
            'people' => StockTakeCodes::peopleAt($store),
        ]);
    }

    public function storeJoin(Request $request, Vendor $vendor, Store $store): RedirectResponse
    {
        $this->mustHoldStoreKey($request, $vendor, $store);

        $data = $request->validate([
            'counter' => ['required', 'string', 'regex:/^[cs]\d+$/'],
            'code'    => ['required', 'digits:6'],
        ], [
            'counter.required' => 'Pick your name.',
            'code.required'    => 'Type your 6-digit code.',
            'code.digits'      => 'Your code is 6 digits.',
        ]);

        $user = app(StockTakeCodes::class)->attempt($store, $data['counter'], $data['code']);

        $this->signIn($request, $vendor, $user, $this->counters->storeJoinUrl($store));

        // Counting at this branch from here on.
        \App\Services\ActiveStore::set($vendor, $user, $store->id);

        return redirect()->route('stock-take.index', ['vendor' => $vendor->slug]);
    }

    /** Sign out: back to where they signed in, ready for the next person on the phone. */
    public function signOut(Request $request, Vendor $vendor): RedirectResponse
    {
        $back = (string) $request->cookie('stock_take_join');

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($back !== '' && str_starts_with($back, url('/stock-take/'))) {
            return redirect($back);
        }

        return redirect($this->counters->joinUrl($vendor) ?? route('login'));
    }

    /**
     * Signed in with a code: Stock Take only, and this phone remembers where
     * to sign in again if the session ends.
     */
    private function signIn(Request $request, Vendor $vendor, User $user, string $joinUrl): void
    {
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(ConfineCountingCodeSession::SESSION_KEY, $vendor->id);
        $request->session()->put(ConfineCountingCodeSession::SESSION_KEY.'_vendor', $vendor->slug);

        Cookie::queue(cookie('stock_take_join', $joinUrl, 60 * 24 * 60, '/stock-take'));
    }

    private function page(Vendor $vendor, ?string $key): View
    {
        return view('stock-take.join', [
            'vendor' => $vendor,
            'title'  => $vendor->name,
            'action' => route('stock-take.join.attempt', ['vendor' => $vendor->slug, 'k' => $key]),
            'key'    => $key,
            'people' => StockTakeCounter::query()
                ->where('vendor_id', $vendor->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (StockTakeCounter $counter) => ['value' => (string) $counter->id, 'name' => $counter->name]),
        ]);
    }

    private function mustHoldStoreKey(Request $request, Vendor $vendor, Store $store): void
    {
        $real = (string) $store->stock_take_join_key;
        $sent = (string) ($request->query('k') ?? $request->input('k'));

        abort_unless(
            $vendor->hasStockTake() && (int) $store->vendor_id === (int) $vendor->id && $real !== '' && hash_equals($real, $sent),
            404,
        );
    }

    private function mustHoldKey(Request $request, Vendor $vendor): void
    {
        $real = (string) $vendor->stock_take_join_key;
        $sent = (string) ($request->query('k') ?? $request->input('k'));

        // Retired by the owner: the printed shop-wide QR never opens again.
        abort_unless($vendor->hasStockTake() && $vendor->stock_take_shop_qr_retired_at === null && $real !== '' && hash_equals($real, $sent), 404);
    }
}

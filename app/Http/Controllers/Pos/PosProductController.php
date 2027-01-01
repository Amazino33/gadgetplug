<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductStoreStock;
use App\Models\ProductUnit;
use App\Models\Store;
use App\Models\Vendor;
use App\Services\Inventory\NegativeStock;
use App\Services\Inventory\TillStore;
use App\Services\Pos\HalfPricing;
use App\Services\Pos\PosPriceFloor;
use App\Services\Pos\SaleLineCosting;
use App\Services\Products\PriceBelowCost;
use App\Services\Products\SalesPopularity;
use App\Services\Products\SearchShortcuts;
use App\Support\ProductSearch;
use App\Support\Quantity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;

class PosProductController extends Controller
{
    /** @var array<int, int> product id → sales at this branch lately, for search ranking */
    private array $soldHere = [];

    /** @var array<int, array> product id → learned search words that count */
    private array $learned = [];

    /** The till's branch, loaded once by branchCatalogue() for format(). */
    private ?Store $branch = null;

    public function __construct(
        private PosPriceFloor $priceFloor,
        private SalesPopularity $popularity,
        private SearchShortcuts $shortcuts,
    ) {}

    // Full catalogue for IndexedDB seed (called once on login).
    //
    // Scoped to the cashier's branch at the SOURCE, not on the screen. This
    // payload is written straight into IndexedDB on whatever device the
    // cashier is holding and is only refreshed at the next login, so anything
    // returned here can be seen — and attempted — offline for days. Filtering
    // in the client would leave another branch's catalogue sitting on the
    // device; filtering here means it never arrives.
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            // Paging. A catalogue of thousands built in one response ran past
            // shared hosting's memory limit (8,000 products peaked near 180MB),
            // the request died, and the till silently kept whatever copy it
            // had — so only products a cashier had searched for would scan.
            // The till now asks for a page at a time, in id order.
            'after_id' => 'nullable|integer|min:0',
            'limit' => 'nullable|integer|min:1|max:1000',
        ]);

        $vendor = Vendor::findOrFail($request->vendor_id);
        $this->soldHere = $this->popularity->forStore((int) $request->vendor_id, TillStore::resolve($request->user(), (int) $request->vendor_id));

        $products = $this->branchCatalogue($request)
            ->with(['media', 'units', 'barcodes'])
            // Without a limit: the whole catalogue, exactly as before, for a
            // till still running the older code.
            ->when($request->filled('limit'), fn ($q) => $q
                ->where('products.id', '>', (int) $request->input('after_id', 0))
                ->orderBy('products.id')
                ->limit((int) $request->input('limit')))
            ->get();

        $this->learned = $this->shortcuts->learnedFor($products->modelKeys());
        $products = $products->map(fn ($p) => $this->format($p, $vendor));

        return response()->json($products);
    }

    /**
     * Seconds re-read before the till's cursor. A sale or edit whose
     * transaction began before the last check but committed after it carries
     * an earlier updated_at; sending a product twice is harmless, missing one
     * is not.
     */
    private const CHANGES_OVERLAP_SECONDS = 60;

    /** Past this many changed products, the till is told to reload in full. */
    private const CHANGES_MAX = 1000;

    /** A cursor older than this is not worth catching up from. */
    private const CHANGES_MAX_AGE_SECONDS = 86400;

    /**
     * What has changed in this till's catalogue since it last asked.
     *
     * The till used to download its whole catalogue every ten minutes —
     * thousands of products per till, changed or not — and on shared hosting
     * that was a real share of the load. Now it downloads the whole thing once
     * (sign-in, page load) and afterwards only asks this, on a timer or when
     * the cashier presses refresh: the products touched since its cursor, the
     * ones it should drop, and how many it ought to be holding in all. A
     * product deleted outright leaves nothing behind to report, so a count
     * that disagrees is the till's cue to reload in full.
     *
     * Without `since` it answers only the cursor, total and build, which is
     * what the till takes before a full download.
     *
     * `build` is the till bundle the server is now serving, so a till still
     * running an older one can say a new version is ready.
     */
    public function changes(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'since' => 'nullable|integer|min:0',
        ]);

        // Taken before anything is read: a write landing during this request
        // falls inside the next window rather than between two.
        $cursor = now()->timestamp;
        $answer = ['cursor' => $cursor, 'build' => $this->tillBuild()];

        if (! $request->filled('since')) {
            return response()->json($answer + ['total' => $this->branchCatalogue($request)->count()]);
        }

        $since = (int) $request->input('since');

        if ($cursor - $since > self::CHANGES_MAX_AGE_SECONDS) {
            return response()->json($answer + ['full' => true]);
        }

        $vendorId = (int) $request->vendor_id;
        $storeId = TillStore::resolve($request->user(), $vendorId);
        // now()->setTimestamp keeps the app's timezone, which is how
        // updated_at is written; Carbon 3's createFromTimestamp would be UTC.
        $from = now()->setTimestamp($since - self::CHANGES_OVERLAP_SECONDS);

        // Not narrowed to this branch: a product moved away from it has to
        // be reported so the till drops it.
        $ids = Product::where('vendor_id', $vendorId)->where('updated_at', '>=', $from)->pluck('id')
            ->merge(ProductStoreStock::where('store_id', $storeId)->where('updated_at', '>=', $from)->pluck('product_id'))
            ->merge(ProductUnit::join('products', 'products.id', '=', 'product_units.product_id')
                ->where('products.vendor_id', $vendorId)
                ->where('product_units.updated_at', '>=', $from)
                ->pluck('product_units.product_id'))
            ->merge(ProductBarcode::where('vendor_id', $vendorId)->where('updated_at', '>=', $from)->pluck('product_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->count() > self::CHANGES_MAX) {
            return response()->json($answer + ['full' => true]);
        }

        $changed = collect();

        if ($ids->isNotEmpty()) {
            $vendor = Vendor::findOrFail($vendorId);
            $this->soldHere = $this->popularity->forStore($vendorId, $storeId);

            $products = $this->branchCatalogue($request)
                ->with(['media', 'units', 'barcodes'])
                ->whereIn('products.id', $ids->all())
                ->get();

            $this->learned = $this->shortcuts->learnedFor($products->modelKeys());
            $changed = $products->map(fn ($p) => $this->format($p, $vendor))->values();
        }

        // Touched but no longer sellable here: sold out, unpublished, hidden
        // from the till or moved to another branch.
        $removed = $ids->diff($changed->pluck('id'))->values();

        return response()->json($answer + [
            'changed' => $changed,
            'removed' => $removed,
            'total' => $this->branchCatalogue($request)->count(),
        ]);
    }

    /** The till bundle's file name as the server now serves it; null if unknown. */
    private function tillBuild(): ?string
    {
        try {
            return basename((string) parse_url(Vite::asset('resources/js/pos/main.jsx'), PHP_URL_PATH)) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Why a scanned code is not on sale at this till, in words a cashier can
     * pass on.
     *
     * Asked only after a scan found nothing. "No product for barcode" was all a
     * till could say, whether the code is unknown or belongs to a product that
     * is a draft, hidden from the Sales Point, at another branch or out of
     * stock — four problems with four different fixes, all looking the same.
     */
    public function whyNotSellable(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'code' => 'required|string|max:100',
        ]);

        $code = trim($request->code);

        $product = Product::where('vendor_id', $request->vendor_id)
            ->where(fn ($q) => $q
                ->where('barcode', $code)
                ->orWhere('sku', $code)
                ->orWhereIn('id', ProductBarcode::select('product_id')
                    ->where('vendor_id', $request->vendor_id)
                    ->where('barcode', $code))
                // A unit's own SKU (ALC-CASTLI-0042-CR12) opens that unit.
                ->orWhereIn('id', ProductUnit::select('product_id')
                    ->where('vendor_id', $request->vendor_id)
                    ->where('sku', $code)))
            ->first();

        if ($product === null) {
            return response()->json(['found' => false]);
        }

        $storeId = TillStore::resolve($request->user(), (int) $request->vendor_id);
        $vendor = Vendor::find($request->vendor_id);

        $live = Product::whereKey($product->id)->published()->exists();
        $row = ProductStoreStock::where('product_id', $product->id)->where('store_id', $storeId)->first();
        $onShelf = $row ? Quantity::sub($row->quantity, $row->reserved) : 0;

        $reason = match (true) {
            ! $live => 'it is not published (it is a draft, archived or scheduled). Set its Status to Published.',
            ! $product->show_in_pos => '"Show in POS" is turned off on the product.',
            (int) $product->store_id !== $storeId => $this->otherBranchReason((int) $product->store_id, $storeId),
            $onShelf <= 0 && ! NegativeStock::allowed($product, $vendor, $storeId) => 'it has no stock at this branch. Add stock with a count, a procurement or Stock Adjustment — or allow selling below zero.',
            default => null,
        };

        return response()->json([
            'found' => true,
            'name' => $product->name,
            'reason' => $reason,
        ]);
    }

    /** Names both branches, so the cashier knows where to sign in instead. */
    private function otherBranchReason(int $homeId, int $tillId): string
    {
        $names = Store::whereIn('id', [$homeId, $tillId])->pluck('name', 'id');
        $home = $names[$homeId] ?? 'another branch';
        $till = $names[$tillId] ?? 'this branch';

        return "it is at {$home}, and this till is signed in to {$till}. Sign out and choose {$home} to sell it.";
    }

    /**
     * Products matching a name search that live at another of this shop's
     * branches, for a search that found nothing here.
     *
     * A product homed at one branch never appears on another branch's till,
     * and a cashier signed in to the wrong branch saw only "No product
     * matches" — then created the product again, and again. Names and branch
     * names only: no prices or stock from a branch this till does not sell for.
     */
    public function elsewhere(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'q' => 'required|string|min:2|max:100',
        ]);

        $vendorId = (int) $request->vendor_id;
        $storeId = TillStore::resolve($request->user(), $vendorId);
        $q = trim($request->q);

        $products = Product::visibleInPos()
            ->where('products.vendor_id', $vendorId)
            ->where('products.store_id', '!=', $storeId)
            ->where(fn ($query) => $query
                ->where('barcode', $q)
                ->orWhere('sku', $q)
                ->orWhere(fn ($words) => ProductSearch::apply($words, $q, ['products.name', 'products.sku', 'products.brand', 'products.search_keywords'])))
            ->orderBy('products.name')
            ->limit(5)
            ->get(['products.id', 'products.name', 'products.store_id']);

        $branches = Store::whereIn('id', $products->pluck('store_id')->push($storeId)->unique())->pluck('name', 'id');

        return response()->json([
            'here' => $branches[$storeId] ?? null,
            'products' => $products->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'branch' => $branches[$p->store_id] ?? null,
            ])->values(),
        ]);
    }

    /**
     * Makes a unit the one this product goes into the cart as.
     *
     * Any cashier may: it changes how the till behaves, not what anything
     * costs. Scoped like every other call here — the product and the unit
     * must both belong to the vendor the till is signed in to.
     */
    public function setDefaultUnit(Request $request, int $productId): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'unit_id' => 'required|integer',
        ]);

        $product = Product::where('vendor_id', $request->vendor_id)->findOrFail($productId);

        $unit = ProductUnit::where('product_id', $product->id)
            ->where('is_active', true)
            ->findOrFail($request->unit_id);

        $product->update(['default_unit_id' => $unit->id]);

        return response()->json(['default_unit_id' => $unit->id]);
    }

    /**
     * Counts a word a cashier searched with before picking this product
     * (see SearchShortcuts). Any cashier may: it only changes what search
     * shows first, and only once the same pair has been seen again.
     */
    public function learnSearch(Request $request, int $productId): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'term' => 'required|string|max:100',
        ]);

        $this->shortcuts->record((int) $request->vendor_id, $productId, $request->term);

        return response()->json(['ok' => true]);
    }

    // Live search by barcode, SKU, or name
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'vendor_id' => 'required|integer',
            'q' => 'required|string|min:1',
        ]);

        $vendor = Vendor::findOrFail($request->vendor_id);
        $q = $request->q;

        // Scoped identically to index(). Search matters just as much: it is
        // the till's fallback when a barcode misses the local cache, so an
        // unscoped search would hand another branch's product straight to a
        // cashier who could then try to sell it.
        $products = $this->branchCatalogue($request)
            ->where(fn ($query) => $query
                ->where('barcode', $q)
                ->orWhere('sku', $q)
                // The name, SKU or brand holding every typed word, in any
                // order (see App\Support\ProductSearch).
                ->orWhere(fn ($words) => ProductSearch::apply($words, $q, ['products.name', 'products.sku', 'products.brand', 'products.search_keywords']))
                // A word staff taught it (see SearchShortcuts).
                ->orWhereIn('products.id', SearchShortcuts::productIdsMatching((int) $request->vendor_id, $q))
                // A second barcode, or a unit's own (a crate's code).
                ->orWhereIn('products.id', ProductBarcode::select('product_id')
                    ->where('vendor_id', $request->vendor_id)
                    ->where('barcode', $q))
                // A unit's own SKU, e.g. ALC-CASTLI-0042-CR12.
                ->orWhereIn('products.id', ProductUnit::select('product_id')
                    ->where('vendor_id', $request->vendor_id)
                    ->where('sku', $q))
            )
            ->with(['media', 'units', 'barcodes'])
            // More than are sent, so the twenty sent are the likeliest rather
            // than the first twenty the database happened to find.
            ->limit(60)
            ->get();

        $this->soldHere = $this->popularity->forStore((int) $request->vendor_id, TillStore::resolve($request->user(), (int) $request->vendor_id));
        $first = ProductSearch::words($q)[0] ?? '';
        $this->learned = $this->shortcuts->learnedFor($products->modelKeys());

        $products = $products
            ->sortBy(fn (Product $p) => [
                // The code typed, exactly.
                ($p->barcode === $q || $p->sku === $q) ? 0 : 1,
                // A name that starts with what was typed.
                ($first !== '' && str_starts_with(implode(' ', ProductSearch::words($p->name)), $first)) ? 0 : 1,
                // What this branch sells most.
                -($this->soldHere[$p->id] ?? 0),
                $p->name,
            ])
            ->take(20)
            ->values()
            ->map(fn ($p) => $this->format($p, $vendor));

        return response()->json($products);
    }

    /**
     * The products this till may sell: homed at the cashier's branch, and
     * holding stock there.
     *
     * The branch comes from TillStore::resolve() — the same resolution the
     * sale path has used since Phase 4, so what the till displays and what it
     * decrements can never disagree about which shop it is standing in.
     *
     * Availability is read from that branch's product_store_stock row rather
     * than the products mirror. Under one-home-store the two are equal, but
     * the row is the figure AdjustStockAction actually guards on, and reading
     * the same number the server will enforce is what keeps the display honest.
     */
    private function branchCatalogue(Request $request)
    {
        $storeId = TillStore::resolve($request->user(), (int) $request->vendor_id);
        $this->branch = Store::find($storeId);

        // A product this branch sells below zero stays on the till with
        // nothing on the shelf — that is the whole point of allowing it. The
        // branch's own setting decides, or the shop's when it has none.
        $branchAllowsNegative = NegativeStock::atBranch(Vendor::find($request->vendor_id), $this->branch);

        return Product::visibleInPos()
            ->where('products.vendor_id', $request->vendor_id)
            ->where('products.store_id', $storeId)
            ->where(fn ($stocked) => $stocked
                ->whereExists(fn ($q) => $q
                    ->selectRaw('1')
                    ->from('product_store_stock')
                    ->whereColumn('product_store_stock.product_id', 'products.id')
                    ->where('product_store_stock.store_id', $storeId)
                    ->whereRaw('product_store_stock.quantity - product_store_stock.reserved > 0'))
                ->orWhere('products.negative_stock_override', true)
                ->when($branchAllowsNegative, fn ($q) => $q->orWhereNull('products.negative_stock_override')))
            ->select($this->columns())
            ->addSelect([
                'store_quantity' => ProductStoreStock::select('quantity')
                    ->whereColumn('product_id', 'products.id')
                    ->where('store_id', $storeId)
                    ->limit(1),
                'store_reserved' => ProductStoreStock::select('reserved')
                    ->whereColumn('product_id', 'products.id')
                    ->where('store_id', $storeId)
                    ->limit(1),
            ]);
    }

    // cost_price and allow_pos_price_override are selected only to work out the
    // floor and the below-cost flags below — neither is ever returned. What a product cost the store is
    // nobody's business at the till, and this payload is cached in IndexedDB on
    // whatever device the cashier happens to be holding.
    private function columns(): array
    {
        return [
            'products.id', 'products.name', 'products.sku', 'products.barcode',
            'products.price', 'products.cost_price',
            'products.allow_pos_price_override', 'products.stock_quantity',
            'products.reserved_stock', 'products.low_stock_threshold',
            'products.vendor_id', 'products.store_id',
            'products.base_unit', 'products.wholesale_price', 'products.half_price',
            'products.default_unit_id', 'products.negative_stock_override',
            'products.brand', 'products.search_keywords',
        ];
    }

    private function format(Product $p, Vendor $vendor): array
    {
        $minPrice = $this->priceFloor->floorFor($p, (float) ($vendor->pos_min_margin_percent ?? 0));

        return [
            'id' => $p->id,
            'name' => $p->name,
            // Searched on the device too: "dark lovely" finds the cream.
            'brand' => $p->brand,
            // Sales it was in at this branch over the last 30 days: the
            // device's search puts the everyday item first.
            'sold_30d' => $this->soldHere[$p->id] ?? 0,
            // The shop's own words for it: keywords, and what staff taught.
            'search_terms' => SearchShortcuts::terms($p->search_keywords, $this->learned[$p->id] ?? []),
            'sku' => $p->sku,
            'barcode' => $p->barcode,
            'price' => (float) $p->price,
            'min_price' => $minPrice,
            // False when the product is locked, has no recorded cost, or is
            // already priced at its floor — in every case there's nothing to
            // haggle over, so the till shouldn't offer the option.
            'can_negotiate' => $minPrice < (float) $p->price,
            // Yes/no only: whether this price is at or below what the goods
            // cost. The cost itself never reaches the device; the till uses
            // these to warn the cashier before a sale loses money.
            'below_cost' => PriceBelowCost::isAtOrBelow($p->price, SaleLineCosting::knownCost($p->cost_price), 1),
            'wholesale_below_cost' => PriceBelowCost::isAtOrBelow($p->wholesale_price, SaleLineCosting::knownCost($p->cost_price), 1),
            // The branch's own figures — storeAvailable()/isStoreLowStock()
            // read the store_quantity/store_reserved selected above and fall
            // back to the mirror when they are absent.
            'available_stock' => $p->storeAvailable(),
            'is_low_stock' => $p->isStoreLowStock(),
            // Shown to the cashier so an override of an online reservation is
            // a deliberate choice, not a blind one — the goods are still
            // physically here (available_stock already accounts for this),
            // but someone is counting on them.
            'reserved' => $p->storeReserved(),
            'image' => $p->getFirstMediaUrl('product-images', 'thumb'),

            // ── Selling units ──
            // Signed, unlike available_stock: a product sold below zero shows
            // what is owed rather than a flat 0.
            'on_hand' => $p->storeQuantity(),
            'base_unit' => $p->base_unit ?: 'Piece',
            'default_unit_id' => $p->default_unit_id,
            'allow_negative' => NegativeStock::allowed($p, $vendor, $this->branch),
            'units' => $this->formatUnits($p, $vendor),
            // Every code this product answers to; unit_id null = base unit.
            // A bigger unit's SKU is listed with its barcodes: the till already
            // opens the right unit for any code in this list, and a SKU typed
            // or scanned is just another code for it.
            'barcodes' => $p->relationLoaded('barcodes')
                ? $p->barcodes->map(fn ($b) => ['barcode' => $b->barcode, 'unit_id' => $b->product_unit_id])
                    ->concat($p->relationLoaded('units')
                        ? $p->units->filter(fn ($u) => ! $u->is_base && filled($u->sku))
                            ->map(fn ($u) => ['barcode' => $u->sku, 'unit_id' => $u->id])
                        : [])
                    ->values()
                : [],
        ];
    }

    /**
     * The units the till may sell this product in, each with its own floors.
     *
     * Floors are worked out here, as min_price always was, so what it costs
     * the shop never reaches the device — only how low a price may go.
     */
    private function formatUnits(Product $p, Vendor $vendor): array
    {
        if (! $p->relationLoaded('units')) {
            return [];
        }

        $margin = (float) ($vendor->pos_min_margin_percent ?? 0);
        $halves = Quantity::allowsHalves($vendor);
        $costEach = SaleLineCosting::knownCost($p->cost_price);

        return $p->units->where('is_active', true)->map(function (ProductUnit $u) use ($p, $margin, $halves, $costEach) {
            // The base unit's retail price is the product's own price, which
            // for a resold listing is quoted live from the supplier.
            $price = $u->is_base ? (float) $p->price : (float) $u->price;
            $wholesale = $u->is_base
                ? ($p->wholesale_price !== null ? (float) $p->wholesale_price : null)
                : ($u->wholesale_price !== null ? (float) $u->wholesale_price : null);
            $factor = max(1, (int) $u->conversion_factor);

            // What half of this unit sells for at retail — set, or half the
            // price. Only a shop that sells halves is sent it; the till works
            // out the wholesale half itself, which is always exactly half.
            $half = [];
            if ($halves) {
                $halfPrice = HalfPricing::listHalfPrice($p, $u, 'retail');
                $half = [
                    'half_price' => $halfPrice,
                    'half_below_cost' => PriceBelowCost::isAtOrBelow($halfPrice, $costEach, $factor / 2),
                ];
            }

            return $half + [
                'id' => $u->id,
                'name' => $u->name,
                'conversion_factor' => (int) $u->conversion_factor,
                'is_base' => (bool) $u->is_base,
                'price' => $price,
                'wholesale_price' => $wholesale,
                'min_price' => $this->priceFloor->floorForUnit($p, $u, 'retail', $margin),
                'wholesale_min_price' => $wholesale !== null
                    ? $this->priceFloor->floorForUnit($p, $u, 'wholesale', $margin)
                    : null,
                'sort_order' => (int) $u->sort_order,
                // Yes/no only, as on the product: the cost stays off the device.
                'below_cost' => PriceBelowCost::isAtOrBelow($price, $costEach, $factor),
                'wholesale_below_cost' => PriceBelowCost::isAtOrBelow($wholesale, $costEach, $factor),
            ];
        })->values()->all();
    }
}

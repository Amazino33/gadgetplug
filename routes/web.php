<?php

use App\Http\Controllers\Admin\AdminProductCatalogueController;
use App\Http\Controllers\AffiliateClickController;
use App\Http\Controllers\CashBookFormController;
use App\Http\Controllers\CashHandoffController;
use App\Http\Controllers\DispatchPageController;
use App\Http\Controllers\FreeShopApplicationController;
use App\Http\Controllers\FreeShopSignupController;
use App\Http\Controllers\FreeShopVerificationPhotoController;
use App\Http\Controllers\Payment\PaystackCallbackController;
use App\Http\Controllers\Payment\PaystackWebhookController;
use App\Http\Controllers\Pos\PosReceiptController;
use App\Http\Controllers\PosSalesExportDownloadController;
use App\Http\Controllers\ProcurementWizardController;
use App\Http\Controllers\PublicReceiptController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\SettlementStatementController;
use App\Http\Controllers\Statements\SharedStatementController;
use App\Http\Controllers\StockTake\StockTakeAppController;
use App\Http\Controllers\StockTake\StockTakeCountController;
use App\Http\Controllers\StockTake\StockTakeJoinController;
use App\Http\Controllers\StockTake\StockTakeManagerController;
use App\Http\Controllers\StockTake\StockTakeManagerWorkController;
use App\Http\Controllers\StockTake\StockTakePwaController;
use App\Http\Controllers\StockTake\StockTakeQrController;
use App\Http\Controllers\StoreAccountCloseController;
use App\Http\Controllers\Storefront\FeedActionController;
use App\Http\Controllers\Storefront\FeedController;
use App\Http\Controllers\Storefront\LegalPolicyController;
use App\Http\Controllers\Storefront\SitemapController;
use App\Http\Controllers\TourProgressController;
use App\Http\Controllers\Vendor\ProductCatalogueController;
use App\Http\Controllers\VendorInviteController;
use App\Http\Middleware\EnsureCanRecordPurchases;
use App\Http\Middleware\EnsureCanUseStockTake;
use App\Http\Middleware\RedirectVendorToDashboard;
use App\Models\Vendor;
use App\Support\AppVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Volt::route('/', 'pages.product-catalog')
    ->middleware(RedirectVendorToDashboard::class)
    ->name('home');
Route::redirect('/vendor', '/plug');

// Which deploy is live: open panels check it and refresh themselves at a safe moment.
Route::get('/app-version', fn () => response()->json(['v' => AppVersion::current()])->header('Cache-Control', 'no-store'))
    ->middleware('throttle:120,1')->name('app.version');
Volt::route('/track', 'pages.track-order')->name('track-order');
Route::get('/privacy-policy', [LegalPolicyController::class, 'privacy'])->name('privacy-policy');
Route::get('/terms', [LegalPolicyController::class, 'terms'])->name('terms');
Route::get('/terms-of-service', [LegalPolicyController::class, 'terms'])->name('terms.service');
Route::get('/affiliate-terms', [LegalPolicyController::class, 'affiliateTerms'])->name('affiliate-terms');
Route::get('/refund-policy', [LegalPolicyController::class, 'refundPolicy'])->name('refund-policy');
Route::get('/legal/{slug}', [LegalPolicyController::class, 'show'])->name('legal.show');
Volt::route('/product/{product:slug}', 'pages.product-detail')->name('product.show');
// A store's own page — where the feed's store line lands, so a customer who
// likes one product can see the rest of what that shop sells.
// Every store that sells online, verified first — where "Browse Verified
// Plugs" on the home hero lands.
Volt::route('/stores', 'pages.stores')->name('stores.index');
Volt::route('/store/{vendor:slug}', 'pages.vendor-store')->name('store.show');
Volt::route('/cart', 'pages.cart')->name('cart');

// Every customer-visible page, on the storefront host. robots.txt points here.
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

// The social feed's data, called on every scroll. Kept as plain JSON routes
// rather than Livewire methods so the payload is exactly what a post needs and
// nothing more — this runs on mobile data.
Route::get('/feed/posts', [FeedController::class, 'index'])->name('feed.posts');
Route::get('/feed/categories', [FeedController::class, 'categories'])->name('feed.categories');

// What a tap on a post does. Every rule is enforced in the controller as well
// as in the interface — the UI gate is a courtesy, this is the control.
//
// Bound on :id explicitly. Product::getRouteKeyName() is 'slug' for the sake of
// the public product URL, but a feed post is addressed by id — that is what the
// JSON payload carries and what the client posts. Without the field here the
// binding looked for a slug equal to "123", found nothing, and answered 404 to
// every tap: visibly on Buy Now, which navigates, and silently on the other
// three, whose fetch failure was swallowed and rolled the button back.
//
// route() honours the binding field when generating these too, so the tests
// exercise the same URL the browser does rather than a slug URL nothing calls.
Route::post('/feed/{product:id}/like', [FeedActionController::class, 'like'])->name('feed.like');
Route::post('/feed/{product:id}/save', [FeedActionController::class, 'save'])->name('feed.save');
Route::post('/feed/{product:id}/share', [FeedActionController::class, 'share'])->name('feed.share');
Route::post('/feed/{product:id}/buy', [FeedActionController::class, 'buyNow'])->name('feed.buy');
Volt::route('/checkout', 'checkout')->name('checkout');

Route::get('/payment/callback', PaystackCallbackController::class)->name('payment.callback');

// Server-to-server confirmation from Paystack, for the customer who pays and
// closes the tab before the redirect above. Excluded from CSRF in
// bootstrap/app.php; authenticated by the x-paystack-signature header instead.
Route::post('/paystack/webhook', PaystackWebhookController::class)->name('paystack.webhook');

// The rider's page for one platform-dispatched order. No login: reached only
// by the signed, 48-hour link GadgetPlug sends the logistics company, and
// tied to the current assignment (v). Marking delivered needs the customer's
// code; the POST goes back to the same signed address and is rate limited.
Route::middleware('signed')->whereNumber(['order', 'v'])->group(function () {
    Route::get('/dispatch/{order}/{v}', [DispatchPageController::class, 'show'])->name('dispatch.show');
    Route::post('/dispatch/{order}/{v}', [DispatchPageController::class, 'deliver'])
        ->middleware('throttle:10,1')
        ->name('dispatch.deliver');
});

// A finalised monthly statement, opened from the link it was sent with. No
// login: signed, bound to the branch, 14 days, revocable (SharedStatementController).
Route::middleware(['signed', 'throttle:30,1'])->whereNumber('store')->whereAlphaNumeric('token')->group(function () {
    Route::get('/statement/{store}/{token}', [SharedStatementController::class, 'show'])
        ->name('statements.shared');
    Route::get('/statement/{store}/{token}/pdf', [SharedStatementController::class, 'pdf'])
        ->name('statements.shared.pdf');
});

Route::get('/r/{code}', [AffiliateClickController::class, 'redirect'])->name('affiliate.click');

Route::get('/affiliate/join', function () {
    if (auth()->check()) {
        return redirect()->route('account.affiliate-apply');
    }

    session()->put('url.intended', route('account.affiliate-apply', absolute: false));

    return view('pages.affiliate-join');
})->name('affiliate.join');

// The free plan: a small business signs itself up, is reviewed by the
// platform admin, and gets a shop link. Rate limits are named limiters
// (AppServiceProvider) so the link check and the submit keep separate counts.
Route::get('/become-a-vendor', [FreeShopSignupController::class, 'create'])
    ->name('free-shop.create');
Route::post('/become-a-vendor', [FreeShopSignupController::class, 'store'])
    ->middleware('throttle:free-shop-signup')
    ->name('free-shop.store');
Route::get('/become-a-vendor/check-link', [FreeShopSignupController::class, 'checkSlug'])
    ->middleware('throttle:free-shop-slug-check')
    ->name('free-shop.check-slug');

Route::middleware('auth')->group(function () {
    Route::get('/my-shop/application', [FreeShopApplicationController::class, 'edit'])
        ->name('free-shop.application.edit');
    Route::put('/my-shop/application', [FreeShopApplicationController::class, 'update'])
        ->middleware('throttle:free-shop-signup')
        ->name('free-shop.application.update');

    // Platform admin only (checked in the controller). Bound by id: the
    // reviewer's link must not change if the shop's link name does.
    Route::get('/platform/free-shops/{vendor:id}/verification-photo', FreeShopVerificationPhotoController::class)
        ->name('free-shop.verification-photo');
});

Route::redirect('/dashboard', '/account')->name('dashboard');

Route::middleware(['auth'])->prefix('account')->group(function () {
    Volt::route('/', 'pages.account.profile')->name('account.profile');
    Volt::route('/orders', 'pages.account.orders')->name('account.orders');
    Volt::route('/wishlist', 'pages.account.wishlist')->name('account.wishlist');
    Volt::route('/become-a-plug', 'pages.account.vendor-apply')->name('account.vendor-apply');
    Volt::route('/become-an-affiliate', 'pages.account.affiliate-apply')->name('account.affiliate-apply');
    Volt::route('/affiliate', 'pages.account.affiliate')->name('account.affiliate');
});

// Super admins only. It used to answer anyone: one visit cleared the cached
// config deploy.sh builds, and every page was slow until the next deploy.
Route::middleware('auth')->get('/nuke-cache', function () {
    abort_unless(auth()->user()?->isSuperAdmin(), 404);

    Artisan::call('optimize:clear');
    if (function_exists('opcache_reset')) {
        opcache_reset();
    }

    return 'Web cache and OPcache destroyed!';
});

Route::get('/invite/{token}', [VendorInviteController::class, 'accept'])
    ->name('vendor.invite.accept');

Route::post('/invite/{token}', [VendorInviteController::class, 'store'])
    ->name('vendor.invite.store');

// The till (Sales Point) — vendor-scoped entry point from the Filament panel.
//
// It lived at /pos until October 2026. In Nigeria "POS" is the card machine, so
// the till was renamed Sales Point and moved here; /pos still redirects (below),
// so installed till icons and bookmarks keep working. Route names keep "pos":
// they are code, not words anyone reads.
Route::get('/sales-point/{vendor:slug}', function (Vendor $vendor) {
    // A blocked account loses the till as well as the panel. Checked at the
    // page rather than only in the API so the terminal never boots and asks
    // for a PIN it is going to refuse anyway.
    if ($vendor->isDashboardBlocked() && ! auth()->user()?->isSuperAdmin()) {
        return response()->view('vendor.blocked', ['vendor' => $vendor], 403);
    }

    // A free (self-signup) shop has no till; back to its own panel.
    if ($vendor->isFreePlan() && ! auth()->user()?->isSuperAdmin()) {
        return redirect()->to(route('filament.vendor.pages.dashboard', ['tenant' => $vendor]));
    }

    return view('pos.index', [
        'vendorId' => $vendor->id,
        'vendorSlug' => $vendor->slug,
        'vendorName' => $vendor->name,
        'panelUrl' => url("/plug/{$vendor->slug}"),
    ]);
})->name('pos.vendor');

// The customer's own copy, opened by the QR on the paper. Public by necessity --
// a customer walking out has no account -- so the random token is the secret, and
// the page never renders the customer's name or phone. Short path keeps the
// printed QR coarse enough to scan off thermal paper.
Route::get('/receipt/{token}', [PublicReceiptController::class, 'show'])
    ->name('receipt.public');
Route::get('/receipt/{token}/pdf', [PublicReceiptController::class, 'pdf'])
    ->name('receipt.public.pdf');
Route::post('/receipt/{token}/loyalty', [PublicReceiptController::class, 'claimLoyalty'])
    ->name('receipt.public.loyalty');

// Where a scanned cash-handover code lands. Authenticated, because the whole
// point is that a named person with the authority to receive cash at that
// branch is the one answering — an anonymous visitor confirming a handover
// would defeat the entire arrangement.
Route::middleware('auth')->group(function () {
    Route::get('/cash/handoff/{token}', [CashHandoffController::class, 'show'])
        ->name('cash.handoff');
    Route::post('/cash/handoff/{token}/confirm', [CashHandoffController::class, 'confirm'])
        ->name('cash.handoff.confirm');
    Route::post('/cash/handoff/{token}/dispute', [CashHandoffController::class, 'dispute'])
        ->name('cash.handoff.dispute');

    // The settlement statement, on screen and as the printable copy. Both read
    // the same frozen payload, so the two can never disagree.
    Route::get('/settlement/{statement}', [SettlementStatementController::class, 'show'])
        ->name('settlement.show');
    Route::get('/settlement/{statement}/pdf', [SettlementStatementController::class, 'pdf'])
        ->name('settlement.pdf');

    // The account close. Same arrangement as the statement above, over the
    // close's own frozen payload rather than the statement's.
    Route::get('/account-close/{close}', [StoreAccountCloseController::class, 'show'])
        ->name('account-close.show');
    Route::get('/account-close/{close}/pdf', [StoreAccountCloseController::class, 'pdf'])
        ->name('account-close.pdf');

    // A blank A4 form for copying a month of the paper cash book. No system
    // figures on it. Gated per branch in the controller.
    Route::get('/cash/book-form/{store}/{month}', CashBookFormController::class)
        ->where('month', '\d{4}-\d{2}')
        ->name('cash.book-form');

    // A shop sales export built in the background. Signed and addressed to
    // the person who asked for it; the link expires with the file.
    Route::get('/exports/pos-sales/{token}', PosSalesExportDownloadController::class)
        ->middleware('signed')
        ->name('pos-sales-export.download');
});

// A sale rendered as an 80mm receipt document, printed from its own page rather
// than out of the POS modal. Session-authenticated and vendor-scoped: it names
// the cashier and customer, so it is not the customer-facing copy.
Route::get('/sales-point/receipt/{sale}', [PosReceiptController::class, 'show'])
    ->middleware('auth')
    ->name('pos.receipt');

// Fallback — bare /sales-point with no vendor context
Route::get('/sales-point', fn () => view('pos.index', [
    'vendorId' => null,
    'vendorSlug' => null,
    'vendorName' => null,
    'panelUrl' => null,
]))->name('pos');

// The till's old address. Every path under it, query string and all, goes to
// the same place under /sales-point, so a till icon installed before the move
// still opens the till.
Route::get('/pos/{path?}', function (Request $request, ?string $path = null) {
    $query = $request->getQueryString();

    return redirect('/sales-point'.($path ? '/'.$path : '').($query ? '?'.$query : ''), 301);
})->where('path', '.*');

// Purchases — the Purchase Terminal and Purchase History, one page with two
// tabs. Sits beside procurement: the wizard and its pages are unchanged.
Route::middleware(['auth', EnsureCanRecordPurchases::class])
    ->prefix('purchases/{vendor:slug}')
    ->name('purchases.')
    ->group(function () {
        Route::get('/', [PurchaseController::class, 'show'])->name('index');
        Route::get('/api/catalogue', [PurchaseController::class, 'catalogue'])->name('catalogue');
        Route::get('/api/lookup', [PurchaseController::class, 'lookup'])->name('lookup');
        Route::get('/api/products', [PurchaseController::class, 'search'])->name('search');
        Route::post('/api/products', [PurchaseController::class, 'storeProduct'])->name('products.store');
        Route::post('/api/search-shortcuts', [PurchaseController::class, 'learnSearch'])->name('search-shortcuts');
        Route::get('/api/suppliers', [PurchaseController::class, 'suppliers'])->name('suppliers');
        Route::post('/api/suppliers', [PurchaseController::class, 'storeSupplier'])->name('suppliers.store');
        Route::get('/api/purchases', [PurchaseController::class, 'index'])->name('history');
        Route::post('/api/purchases', [PurchaseController::class, 'store'])->name('store');
        Route::get('/api/purchases/{purchase}', [PurchaseController::class, 'detail'])
            ->whereNumber('purchase')->name('detail');
        Route::post('/api/purchases/{purchase}/receive', [PurchaseController::class, 'receiveSubmitted'])
            ->whereNumber('purchase')->name('receive');
        Route::post('/api/purchases/{purchase}/reject', [PurchaseController::class, 'reject'])
            ->whereNumber('purchase')->name('reject');
        Route::delete('/api/purchases/{purchase}', [PurchaseController::class, 'destroy'])
            ->whereNumber('purchase')->name('destroy');
        Route::post('/api/purchases/{purchase}/payments', [PurchaseController::class, 'storePayment'])
            ->whereNumber('purchase')->name('payments.store');
    });

// Stock Take as an app on the phone (release 2, A8): its service worker,
// which controls /stock-take/ only (never the till's pages), and the
// home-screen manifest. Before the app's routes, so "sw.js" is never taken
// for a shop's name. No login: a browser fetches these without one.
Route::get('/stock-take/sw.js', [StockTakePwaController::class, 'worker'])->name('stock-take.sw');
Route::get('/stock-take/{vendor:slug}/manifest.webmanifest', [StockTakePwaController::class, 'manifest'])->name('stock-take.manifest');

// The whole Products list for the branch, for the Products page to keep in
// the browser and search, filter, sort and page with no waiting.
Route::get('/vendor-api/{vendor:slug}/products-catalogue', ProductCatalogueController::class)
    ->middleware('auth')->name('vendor.products.catalogue');

// Every vendor's products, for the admin All Products page, the same way.
Route::get('/admin-api/products-catalogue', AdminProductCatalogueController::class)
    ->middleware('auth')->name('admin.products.catalogue');

// Counters sign in here, from the shop's QR code (release 2): their name and a
// 6-digit code, no account to find. Public on purpose; the QR's secret is what
// opens it, and wrong codes are limited per counter and per address.
Route::get('/stock-take/{vendor:slug}/join', [StockTakeJoinController::class, 'show'])->name('stock-take.join');
Route::post('/stock-take/{vendor:slug}/join', [StockTakeJoinController::class, 'join'])
    ->middleware('throttle:20,1')->name('stock-take.join.attempt');
// Each branch's own QR (Phase 5): that branch's counters and staff only.
Route::get('/stock-take/{vendor:slug}/branch/{store}/join', [StockTakeJoinController::class, 'storeShow'])
    ->whereNumber('store')->name('stock-take.store-join');
Route::post('/stock-take/{vendor:slug}/branch/{store}/join', [StockTakeJoinController::class, 'storeJoin'])
    ->whereNumber('store')->middleware('throttle:20,1')->name('stock-take.store-join.attempt');
// A branch's QR to print (store name large): for whoever manages counters there.
Route::get('/stock-take/{vendor:slug}/branch/{store}/qr', [StockTakeQrController::class, 'show'])
    ->whereNumber('store')->middleware('auth')->name('stock-take.store-qr');
Route::post('/stock-take/{vendor:slug}/sign-out', [StockTakeJoinController::class, 'signOut'])
    ->middleware('auth')->name('stock-take.sign-out');

// Stock Take — the phone app: My Tasks and aisle mapping (counting arrives in
// a later step). Admin screens for it live in the vendor panel.
Route::middleware(['auth', EnsureCanUseStockTake::class])
    ->prefix('stock-take/{vendor:slug}')
    ->name('stock-take.')
    ->group(function () {
        $app = StockTakeAppController::class;

        Route::get('/', [$app, 'show'])->name('index');
        Route::get('/api/home', [$app, 'home'])->name('home');
        Route::get('/api/csrf', [$app, 'csrf'])->name('csrf');
        Route::get('/api/aisles', [$app, 'aisles'])->name('aisles');
        Route::get('/api/aisles/{aisle}', [$app, 'aisle'])->whereNumber('aisle')->name('aisle');
        Route::post('/api/aisles/{aisle}/scan', [$app, 'scan'])->whereNumber('aisle')->name('scan');
        Route::post('/api/aisles/{aisle}/products', [$app, 'addProduct'])->whereNumber('aisle')->name('aisle.add');
        Route::post('/api/aisles/{aisle}/map', [$app, 'mapMany'])->whereNumber('aisle')->name('aisle.map');
        Route::get('/api/mapping-catalogue', [$app, 'mappingCatalogue'])->name('mapping-catalogue');
        Route::delete('/api/aisles/{aisle}/products/{product}', [$app, 'removeProduct'])
            ->whereNumber('aisle')->whereNumber('product')->name('aisle.remove');
        Route::get('/api/products', [$app, 'search'])->name('search');
        Route::post('/api/unknown-items', [$app, 'storeUnknown'])->name('unknown.store');
        Route::post('/api/tasks/{task}/finish', [$app, 'finishTask'])->whereNumber('task')->name('tasks.finish');

        // Counting a count or recount task.
        $count = StockTakeCountController::class;

        Route::get('/api/tasks/{task}', [$count, 'show'])->whereNumber('task')->name('tasks.show');
        // Counting offline (release 2): one download, then batches of what was counted.
        Route::get('/api/tasks/{task}/pack', [$count, 'pack'])->whereNumber('task')->name('tasks.pack');
        Route::post('/api/tasks/{task}/sync', [$count, 'sync'])->whereNumber('task')->name('tasks.sync');
        Route::get('/api/tasks/{task}/entries', [$count, 'entries'])->whereNumber('task')->name('tasks.entries');
        Route::post('/api/tasks/{task}/scan', [$count, 'scan'])->whereNumber('task')->name('tasks.scan');
        Route::post('/api/tasks/{task}/pick', [$count, 'pick'])->whereNumber('task')->name('tasks.pick');
        Route::post('/api/tasks/{task}/entries', [$count, 'save'])->whereNumber('task')->name('tasks.save');
        Route::delete('/api/tasks/{task}/entries/{entry}', [$count, 'destroy'])
            ->whereNumber('task')->whereNumber('entry')->name('tasks.entries.destroy');
        Route::post('/api/tasks/{task}/unknown-items', [$count, 'storeUnknown'])->whereNumber('task')->name('tasks.unknown');
        Route::post('/api/tasks/{task}/aisles', [$count, 'addAisle'])->whereNumber('task')->name('tasks.aisles.add');
        Route::get('/api/tasks/{task}/missing', [$count, 'missing'])->whereNumber('task')->name('tasks.missing');
        Route::post('/api/tasks/{task}/submit', [$count, 'submit'])->whereNumber('task')->name('tasks.submit');

        // The Stock Take app for managers: results and approval on one screen.
        $manage = StockTakeManagerController::class;

        Route::get('/manage/{stockTake}', [$manage, 'show'])->whereNumber('stockTake')->name('manage');
        Route::prefix('/api/manage/{stockTake}')->whereNumber('stockTake')->name('manage.')->group(function () use ($manage) {
            Route::get('/board', [$manage, 'board'])->name('board');
            Route::get('/results/{result}/story', [$manage, 'story'])->whereNumber('result')->name('story');
            Route::post('/results/{result}/approve', [$manage, 'approve'])->whereNumber('result')->name('approve');
            Route::post('/results/{result}/reject', [$manage, 'reject'])->whereNumber('result')->name('reject');
            Route::post('/results/{result}/recheck', [$manage, 'recheck'])->whereNumber('result')->name('recheck');
            Route::post('/decide', [$manage, 'decideMany'])->name('decide');
            Route::post('/approve-unflagged', [$manage, 'approveUnflagged'])->name('approve-unflagged');
            Route::get('/recount-people', [$manage, 'recountPeople'])->name('recount-people');
            Route::post('/recount', [$manage, 'recount'])->name('recount');
        });

        // Step 2: running the rest of a stock take in the app.
        $work = StockTakeManagerWorkController::class;

        Route::prefix('/api/manage/{stockTake}')->whereNumber('stockTake')->name('manage.')->group(function () use ($work) {
            Route::get('/tasks', [$work, 'tasks'])->name('tasks');
            Route::post('/tasks', [$work, 'assign'])->name('tasks.assign');
            Route::post('/tasks/warnings', [$work, 'warnings'])->name('tasks.warnings');
            Route::post('/tasks/{task}/cancel', [$work, 'cancelTask'])->whereNumber('task')->name('tasks.cancel');
            Route::post('/tasks/{task}/release', [$work, 'releasePhone'])->whereNumber('task')->name('tasks.release');
            Route::get('/tasks/{task}/entries', [$work, 'taskEntries'])->whereNumber('task')->name('tasks.entries');
            Route::post('/counters', [$work, 'addCounter'])->name('counters.add');
            Route::post('/spot-check', [$work, 'spotCheck'])->name('spot-check');
            Route::get('/not-counted', [$work, 'notCounted'])->name('not-counted');
            Route::get('/unknown', [$work, 'unknown'])->name('unknown');
            Route::get('/unknown/{item}/matches', [$work, 'matches'])->whereNumber('item')->name('unknown.matches');
            Route::post('/unknown/{item}/link', [$work, 'link'])->whereNumber('item')->name('unknown.link');
            Route::post('/unknown/{item}/create', [$work, 'create'])->whereNumber('item')->name('unknown.create');
            Route::post('/unknown/ignore', [$work, 'ignore'])->name('unknown.ignore');
            Route::post('/finish', [$work, 'finish'])->name('finish');
            Route::post('/carry-over', [$work, 'carryOver'])->name('carry-over');
        });
    });

// Procurement Wizard
Route::middleware(['auth'])->prefix('procurement')->name('procurement.')->group(function () {
    Route::get('/create', [ProcurementWizardController::class, 'create'])->name('create');
    Route::post('/supplier/api', [ProcurementWizardController::class, 'storeSupplierApi'])->name('storeSupplierApi');
    Route::post('/supplier', [ProcurementWizardController::class, 'storeSupplier'])->name('storeSupplier');
    Route::get('/items', [ProcurementWizardController::class, 'items'])->name('items');
    Route::post('/items', [ProcurementWizardController::class, 'storeItems'])->name('storeItems');
    Route::get('/logistics', [ProcurementWizardController::class, 'logistics'])->name('logistics');
    Route::post('/logistics', [ProcurementWizardController::class, 'storeLogistics'])->name('storeLogistics');
    Route::get('/financials', [ProcurementWizardController::class, 'financials'])->name('financials');
    Route::post('/financials', [ProcurementWizardController::class, 'storeFinancials'])->name('storeFinancials');
    Route::get('/confirm', [ProcurementWizardController::class, 'confirm'])->name('confirm');
    Route::post('/submit', [ProcurementWizardController::class, 'submit'])->name('submit');
});

// Guided tours: the browser telling us this person has now been shown one, so
// the auto-offer never asks the same person twice.
Route::middleware(['auth'])
    ->post('/tours/progress', [TourProgressController::class, 'store'])
    ->name('tours.progress');

require __DIR__.'/settings.php';

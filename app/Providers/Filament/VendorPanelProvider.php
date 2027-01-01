<?php

namespace App\Providers\Filament;

use App\Filament\Vendor\Pages\Dashboard;
use App\Filament\Vendor\Pages\MyAccount;
use App\Filament\Vendor\Resources\Products\Pages\ListProducts;
use App\Filament\Vendor\Widgets\CustomerDebtOverview;
use App\Filament\Vendor\Widgets\EarningsWidget;
use App\Filament\Vendor\Widgets\InventoryOverviewWidget;
use App\Filament\Vendor\Widgets\RevenueTrendChart;
use App\Filament\Vendor\Widgets\SalesChannelChart;
use App\Filament\Vendor\Widgets\StoreMetricsOverview;
use App\Http\Middleware\ConfineCountingCodeSession;
use App\Http\Middleware\EnforceFreePlan;
use App\Http\Middleware\EnsureUserBelongsToVendor;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\TrackStorePresence;
use App\Models\StockTakeTask;
use App\Models\Vendor;
use App\Services\StockTake\StockTakePending;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class VendorPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('vendor')
            // The site's offline helper: saved pages open with no network (public/sw.js).
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.offline-worker'))
            // An expired page: Livewire asks once to refresh. Filament's own notice
            // is a request too, so it would fail and repeat (see bootstrap/app.php).
            ->disabledErrorNotification(419)
            ->path('plug')
            // Off for staff: no vendor resource declares searchable attributes, so
            // this box could only ever answer "No search results found" — worse
            // than absent, because staff conclude the product isn't in the system.
            // The sidebar menu filter below is what they actually needed. Global
            // search stays enabled on the admin panel.
            ->globalSearch(false)
            ->viteTheme('resources/css/filament/vendor/theme.css')
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Vendor/Resources'), for: 'App\Filament\Vendor\Resources')
            ->discoverPages(in: app_path('Filament/Vendor/Pages'), for: 'App\Filament\Vendor\Pages')
            ->widgets([
                StoreMetricsOverview::class,
                CustomerDebtOverview::class,
                RevenueTrendChart::class,
                SalesChannelChart::class,
                InventoryOverviewWidget::class,
                EarningsWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ConfineCountingCodeSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                TrackStorePresence::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            // Must be tenant middleware, not panel middleware. Filament only
            // resolves the tenant in IdentifyTenant, which sits at the END of
            // the panel middleware stack — so anything registered in
            // ->middleware() above runs while filament()->getTenant() is still
            // null and silently falls through its own no-tenant guard.
            // ->tenantMiddleware() runs immediately after IdentifyTenant, which
            // is the first point the tenant actually exists.
            //
            // isPersistent so Livewire's own update requests are checked too;
            // without it a blocked vendor keeps driving the panel over AJAX on
            // a page that was already open.
            ->tenantMiddleware([
                EnsureUserBelongsToVendor::class,
                // After the membership/block check. A no-op for every vendor
                // that is not on the free (self-signup) plan.
                EnforceFreePlan::class,
                // Someone on a temporary password sees My Account only.
                RequirePasswordChange::class,
            ], isPersistent: true)
            ->tenant(Vendor::class, slugAttribute: 'slug', ownershipRelationship: 'vendors')
            // The person's own account: password, two-factor, sign out
            // elsewhere. Free shops keep theirs on Shop Profile instead.
            ->userMenuItems([
                'profile' => fn (Action $action) => $action
                    ->label('My Account')
                    ->icon(Heroicon::OutlinedUserCircle)
                    ->url(fn (): ?string => filament()->getTenant() ? MyAccount::getUrl() : null)
                    ->visible(fn (): bool => MyAccount::canAccess()),
            ])
            // No ->icon() on the groups: Filament refuses to render a sidebar
            // where a group and its items both carry icons, and the per-item
            // icons are the more useful of the two.
            //
            // Declared here so the order is one list you can read, rather than
            // something inferred from navigationSort values scattered across
            // thirty-five classes. Every group is collapsed on a user's first
            // visit — collapsed() also turns on collapsible(), which is what puts
            // the chevron there — and Filament remembers each person's own
            // expand/collapse choices in local storage from then on.
            ->navigationGroups([
                NavigationGroup::make('Sales Point')->collapsed(),
                NavigationGroup::make('Orders')->collapsed(),
                NavigationGroup::make('Products')->collapsed(),
                NavigationGroup::make('Inventory')->collapsed(),
                NavigationGroup::make('Procurement')->collapsed(),
                NavigationGroup::make('Logistics')->collapsed(),
                NavigationGroup::make('Money')->collapsed(),
                NavigationGroup::make('Reports')->collapsed(),
                NavigationGroup::make('Settings')->collapsed(),
            ])
            ->navigationItems([
                NavigationItem::make('Sales Point Terminal')
                    ->url(fn (): string => url('/sales-point/'.(filament()->getTenant()?->slug ?? '')))
                    ->icon('heroicon-o-computer-desktop')
                    ->group('Sales Point')
                    ->sort(1)
                    ->visible(function () {
                        $user = auth()->user();
                        $vendor = filament()->getTenant();
                        if (! $user || ! $vendor) {
                            return false;
                        }
                        if ($user->isSuperAdmin()) {
                            return true;
                        }
                        setPermissionsTeamId($vendor->id);
                        $user->unsetRelation('roles');

                        return $user->hasPermissionTo('access_pos');
                    }),

                // Purchase Terminal and Purchase History, beside the procurement
                // pages rather than in place of them. Lives outside the panel,
                // like the till, so it is a link rather than a page.
                NavigationItem::make('Purchases')
                    ->url(fn (): string => route('purchases.index', ['vendor' => filament()->getTenant()?->slug ?? '']))
                    ->icon('heroicon-o-inbox-arrow-down')
                    ->group('Procurement')
                    ->sort(0)
                    ->visible(function () {
                        $user = auth()->user();
                        $vendor = filament()->getTenant();
                        if (! $user || ! $vendor) {
                            return false;
                        }
                        if ($user->isSuperAdmin()) {
                            return true;
                        }

                        return $user->hasVendorPermission($vendor->id, 'record_purchases');
                    }),

                // The Stock Take phone app: My Tasks, aisle mapping and
                // counting. Outside the panel, so a link. Shown to anyone with
                // a Stock Take permission or an open task given to them.
                NavigationItem::make('Stock Take (phone)')
                    ->url(fn (): string => route('stock-take.index', ['vendor' => filament()->getTenant()?->slug ?? '']))
                    ->icon('heroicon-o-device-phone-mobile')
                    ->group('Inventory')
                    ->sort(5)
                    // Counts waiting for this person (Phase 5).
                    ->badge(function (): ?string {
                        $user = auth()->user();
                        $vendor = filament()->getTenant();
                        $pending = $user && $vendor ? StockTakePending::for($user, $vendor) : null;

                        return $pending ? (string) $pending['tasks'] : null;
                    })
                    ->visible(function () {
                        $user = auth()->user();
                        $vendor = filament()->getTenant();
                        if (! $user || ! $vendor || ! $vendor->hasStockTake()) {
                            return false;
                        }
                        if ($user->isSuperAdmin()) {
                            return true;
                        }

                        return $user->hasVendorPermission($vendor->id, ['manage_stock_takes', 'perform_stock_takes', 'map_aisles'])
                            || StockTakeTask::query()
                                ->where('vendor_id', $vendor->id)
                                ->where('assigned_to', $user->id)
                                ->open()
                                ->exists();
                    }),

            ])
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup('Settings'),
            ])
            // Moving between panel pages swaps only the page: the menu, styles and
            // scripts stay loaded, so the next page shows at once and its parts
            // load behind it. Apps outside the panel still open as full pages.
            ->spa()
            ->spaUrlExceptions(fn (): array => [
                url('/sales-point').'*',
                url('/purchases').'*',
                url('/stock-take').'*',
                url('/pos').'*',
                url('/procurement').'*',
                url('/admin').'*',
                // The Products list runs its own scripts that expect a full load.
                url('/plug/*/products').'*',
            ])
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            // Panel-level context control, so the store the user is operating
            // in is visible and changeable from every screen — not only from
            // the selector grid.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn () => Blade::render('@livewire(\App\Livewire\ActiveStoreSwitcher::class)'),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => Blade::render("@include('partials.meta-pixel')"),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => Blade::render('<x-barcode-scanner />'),
            )
            // The review banner on every page of a free shop's panel: under
            // review, more info asked for, or live. Renders nothing for paid
            // vendors.
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => view('filament.vendor.partials.free-shop-banner', ['vendor' => filament()->getTenant()]),
            )
            // A stock count waiting for this person (Phase 5), on every page.
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => view('filament.vendor.partials.stock-take-banner'),
            )
            // driver.js and the tour registry, scoped to this panel. Deliberately
            // not in resources/js/app.js: that bundle is shared with the
            // storefront, and shoppers have no use for a staff tour engine.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => Blade::render('<x-vendor-tours />'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => Blade::render('@livewire(\App\Livewire\Assistant\ChatBubble::class)'),
            )
            // In-app tips: skipped when none is live, otherwise loaded lazily
            // after the page so choosing one never slows it down.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('engagement.tip-hook'),
            )
            // Learn GadgetPlug's progress card, at the top of the dashboard
            // only. Lazy and self-hiding (dismissed, all used, no access, or
            // the free plan's own home).
            ->renderHook(
                PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,
                fn (): string => Blade::render('@livewire(\App\Livewire\Engagement\LearnProgressCard::class)'),
                scopes: Dashboard::class,
            )
            // The product pop-up's and the list's scripts, on the Products list only. In <head>
            // so its alpine:init listener is in place before Livewire starts
            // Alpine.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => Blade::render("@vite(['resources/js/product-quick-form.js', 'resources/js/products-list.js'])"),
                scopes: ListProducts::class,
            )
            // Replaces the global search removed above: filters the sidebar itself
            // so staff can jump to a page without scrolling the whole menu.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn () => view('filament.vendor.partials.nav-search'),
            );
    }
}

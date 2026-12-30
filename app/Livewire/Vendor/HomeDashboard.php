<?php

namespace App\Livewire\Vendor;

use App\Filament\Vendor\Pages\ChangePrice;
use App\Filament\Vendor\Pages\SalesReport;
use App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource;
use App\Filament\Vendor\Resources\Orders\OrderResource;
use App\Filament\Vendor\Resources\Products\ProductResource;
use App\Filament\Vendor\Resources\Products\Schemas\ProductForm;
use App\Models\Order;
use App\Models\Product;
use App\Services\ActiveStore;
use App\Services\Pos\CustomerDebtService;
use App\Support\Visibility;
use App\Services\Reporting\SalesReportService;
use App\Support\Pos\BusinessDate;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Lazy;
use Livewire\Component;

/**
 * Loaded just after the page opens (Lazy): the dashboard shows at once with a
 * skeleton here, and today's figures fill in a moment later, instead of the
 * whole page waiting for them.
 */
#[Lazy]
class HomeDashboard extends Component
{
    public function placeholder(): \Illuminate\Contracts\View\View
    {
        return view('livewire.vendor.home-dashboard-skeleton');
    }

    public $storeId;

    public function mount()
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if ($vendor && $user) {
            $this->storeId = ActiveStore::get($vendor, $user)?->id;
        }
    }

    public function render()
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if (! $vendor || ! $user) {
            return view('livewire.vendor.home-dashboard', [
                'tiles' => [],
                'alerts' => [],
            ]);
        }

        // "All stores" adds up every branch: only for those who may see every
        // branch's figures (Visibility::allBranches). Others see one of theirs.
        $allBranches = Visibility::allBranches($vendor, $user);
        $mine = ActiveStore::accessibleFor($vendor, $user);

        if ($this->storeId === null && ! $allBranches) {
            $this->storeId = $mine->first()?->id;
        }

        $storeId = $this->storeId;

        // Stat strip figures
        $reports = app(SalesReportService::class);
        // The Lagos trading day, converted to stored (UTC) time. Lagos-zoned
        // bounds passed straight to the query were compared as if UTC, so the
        // tile ran 01:00–01:00 and missed every sale rung before 01:00.
        [$todayStart, $todayEnd] = BusinessDate::boundsFor(BusinessDate::today());

        $summary = $reports->summary($vendor->id, $todayStart, $todayEnd, $storeId);

        // Low stock count scoped to active store
        // We evaluate this by checking which products are low stock in the active store.
        $productsQuery = Product::where('vendor_id', $vendor->id)
            ->where('status', 'published');

        // Because low stock threshold logic is dynamic in the model methods, we'll fetch products and count.
        // For performance, we can just fetch all products (or only those in stock) and count using isStoreLowStock()
        // Wait, loading all products could be heavy.
        // Store quantities are loaded by ProductResource via leftJoin.
        // Let's do a basic query to count low stock.
        // In this LEAN v1, we can just use the accessor or a simple query.
        $lowStockCount = 0;

        if ($storeId) {
            $lowStockCount = Product::where('vendor_id', $vendor->id)
                ->where('status', 'published')
                ->where('low_stock_threshold', '>', 0)
                ->leftJoin('product_store_stock', function ($join) use ($storeId) {
                    $join->on('products.id', '=', 'product_store_stock.product_id')
                        ->where('product_store_stock.store_id', '=', $storeId);
                })
                ->whereRaw('COALESCE(product_store_stock.quantity, products.stock_quantity) - COALESCE(product_store_stock.reserved, products.reserved_stock) > 0')
                ->whereRaw('COALESCE(product_store_stock.quantity, products.stock_quantity) - COALESCE(product_store_stock.reserved, products.reserved_stock) < products.low_stock_threshold')
                ->count();
        } else {
            // Whole business low stock
            $lowStockCount = Product::where('vendor_id', $vendor->id)
                ->where('status', 'published')
                ->where('low_stock_threshold', '>', 0)
                ->whereRaw(Quantity::availableSql().' > 0')
                ->whereRaw(Quantity::availableSql().' < low_stock_threshold')
                ->count();
        }

        // New orders (pending, confirmed)
        $newOrdersCount = Order::whereHas('items', function ($q) use ($vendor, $storeId) {
            $q->where('vendor_id', $vendor->id);
            if ($storeId) {
                $q->whereHas('storeAllocations', function ($a) use ($storeId) {
                    $a->where('store_id', $storeId);
                });
            }
        })
            ->whereIn('status', ['pending', 'confirmed'])
            ->count();

        $isOwner = $user->isSuperAdmin() || $vendor->isOwner($user);

        // Profit is revenue minus cost, so showing it beside revenue hands over
        // the cost too. It follows view_cost_price, the same single rule the
        // product screens use — not the tile's own view_inventory_reports gate.
        $canSeeCost = ProductForm::canSeeCostPrice();

        // Build Tile Registry
        $tiles = collect([
            [
                'id' => 'record_sale',
                'label' => 'Record Sale',
                'icon' => 'heroicon-o-computer-desktop',
                'route' => url('/sales-point/'.$vendor->slug),
                'permission' => 'access_pos',
                'owner_prominence' => 'secondary',
                'staff_prominence' => 'hero',
                'color' => 'bg-amber-500 text-white',
            ],
            [
                'id' => 'today_sales',
                'label' => "Today's Sales",
                'icon' => 'heroicon-o-banknotes',
                'route' => null,
                'value' => '₦' . number_format($summary['revenue']),
                'subtext' => Visibility::profit($user, $vendor)
                    ? 'Profit: ₦' . number_format($summary['profit'])
                        . ($summary['no_cost_revenue'] > 0 ? ' · ₦' . number_format($summary['no_cost_revenue']) . ' no cost' : '')
                        . (\App\Services\Reporting\ProfitNotes::correction() ? ' (corrected for refunds)' : '')
                    : null,
                'permission' => 'view_inventory_reports',
                'owner_prominence' => 'hidden',
                'staff_prominence' => 'secondary',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
            [
                'id' => 'view_sales',
                'label' => 'View Sales',
                'icon' => 'heroicon-o-presentation-chart-line',
                'route' => SalesReport::getUrl(),
                'permission' => 'view_inventory_reports',
                'owner_prominence' => 'hero',
                'staff_prominence' => 'hidden',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
            [
                'id' => 'add_stock',
                'label' => 'Add Stock',
                'icon' => 'heroicon-o-inbox-arrow-down',
                'route' => route('procurement.create'),
                'permission' => 'manage_procurement',
                'owner_prominence' => 'hero',
                'staff_prominence' => 'hidden',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
            [
                'id' => 'change_price',
                'label' => 'Change Price',
                'icon' => 'heroicon-o-currency-dollar',
                'route' => ChangePrice::getUrl(),
                'permission' => 'edit_products',
                'owner_prominence' => 'hero',
                'staff_prominence' => 'hidden',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
            [
                'id' => 'add_product',
                'label' => 'Add Product',
                'icon' => 'heroicon-o-plus-circle',
                'route' => ProductResource::getUrl('create'),
                'permission' => 'create_products',
                'owner_prominence' => 'hero',
                'staff_prominence' => 'hidden',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
            [
                'id' => 'record_debt_payment',
                'label' => 'Record Debt Payment',
                'icon' => 'heroicon-o-banknotes',
                'route' => CustomerDebtResource::getUrl('index'),
                'subtext' => '₦'.number_format(app(CustomerDebtService::class)->vendorOutstanding($vendor->id)).' outstanding',
                'permission' => 'view_customer_debts',
                'owner_prominence' => 'hero',
                'staff_prominence' => 'hidden',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
            [
                'id' => 'customer_debts',
                'label' => 'Customer Debts',
                'icon' => 'heroicon-o-users',
                'route' => CustomerDebtResource::getUrl('index'),
                'permission' => 'view_customer_debts',
                'owner_prominence' => 'secondary',
                'staff_prominence' => 'secondary',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
            [
                'id' => 'new_orders',
                'label' => 'New Orders',
                'icon' => 'heroicon-o-shopping-bag',
                'route' => OrderResource::getUrl('index'),
                'value' => $newOrdersCount,
                'permission' => 'view_any_order_items',
                'owner_prominence' => 'secondary',
                'staff_prominence' => 'secondary',
                'color' => 'bg-white text-gray-900 border border-gray-200',
            ],
        ])
            ->map(function ($tile) use ($isOwner) {
                $tile['prominence'] = $isOwner ? $tile['owner_prominence'] : $tile['staff_prominence'];
                $tile['is_hero'] = $tile['prominence'] === 'hero';

                return $tile;
            })
            ->filter(function ($tile) use ($vendor, $user, $isOwner) {
                if ($tile['prominence'] === 'hidden') {
                    return false;
                }
                if ($tile['id'] === 'new_orders' && ! $vendor->online_sales_enabled) {
                    return false;
                }
                // The day's takings are a figure to be allowed to see, not part of the job.
                if ($tile['id'] === 'today_sales' && ! Visibility::salesTotals($user, $vendor)) {
                    return false;
                }
                if ($isOwner) {
                    return true;
                }

                return $user->hasVendorPermission($vendor->id, $tile['permission']);
            });

        // Alerts
        $alerts = [];

        // First, and red: money is owed and nobody is down as owing it.
        if ($debtReview = \App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource::needsReviewLabel()) {
            $alerts[] = [
                'id' => 'debts_need_review',
                'label' => $debtReview,
                'icon' => 'heroicon-s-exclamation-circle',
                'color' => 'text-white bg-red-600',
                'route' => \App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource::getUrl('index'),
            ];
        }

        if ($lowStockCount > 0 && ($user->isSuperAdmin() || $vendor->isOwner($user) || $user->hasVendorPermission($vendor->id, 'manage_inventory'))) {
            $alerts[] = [
                'id' => 'low_stock',
                'label' => "{$lowStockCount} items running low on stock",
                'icon' => 'heroicon-s-exclamation-triangle',
                'color' => 'text-amber-600 bg-amber-50',
                'route' => ProductResource::getUrl('index', ['tableFilters' => ['low_stock' => ['isActive' => true]]]), // Adjust based on actual filter
            ];
        }

        if ($newOrdersCount > 0 && ($user->isSuperAdmin() || $vendor->isOwner($user) || $user->hasVendorPermission($vendor->id, 'view_any_order_items'))) {
            $alerts[] = [
                'id' => 'new_orders_alert',
                'label' => "{$newOrdersCount} new orders need fulfillment",
                'icon' => 'heroicon-s-shopping-bag',
                'color' => 'text-blue-600 bg-blue-50',
                'route' => OrderResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'pending']]]),
            ];
        }

        // Greeting Logic
        $hour = Carbon::now('Africa/Lagos')->hour;
        if ($hour < 12) {
            $greeting = 'Good morning';
        } elseif ($hour < 17) {
            $greeting = 'Good afternoon';
        } else {
            $greeting = 'Good evening';
        }

        return view('livewire.vendor.home-dashboard', [
            'vendor' => $vendor,
            'user' => $user,
            'greeting' => $greeting,
            'tiles' => $tiles,
            'alerts' => $alerts,
            // No branch of theirs to show (a member of no branch in a shop with
            // several): no figures rather than the whole business's.
            'summary' => $storeId === null && ! $allBranches ? null : $summary,
            'storeId' => $storeId,
            'stores' => $mine,
            'allBranches' => $allBranches,
            'seesSales' => Visibility::salesTotals($user, $vendor),
        ]);
    }

    public function switchStore($storeId)
    {
        $vendor = filament()->getTenant();

        if (empty($storeId) || $storeId === 'all') {
            if (Visibility::allBranches($vendor, auth()->user())) {
                $this->storeId = null;
            }
        } elseif (ActiveStore::canAccess($vendor, auth()->user(), (int) $storeId)) {
            $this->storeId = $storeId;
            ActiveStore::set($vendor, auth()->user(), $storeId);
        }
    }
}

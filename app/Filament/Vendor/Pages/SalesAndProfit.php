<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Pages;

use App\Filament\Vendor\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Reporting\ReportPeriod;
use App\Services\Reporting\SalesProfit\SalesProfitExport;
use App\Services\Reporting\SalesProfit\SalesProfitFilters;
use App\Services\Reporting\SalesProfit\SalesProfitReport;
use App\Support\Visibility;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Reports → Sales & Profit. Every product sold in a period, what it earned,
 * and which ones lost money — with the tiles, receipts, a price check for the
 * next sale and the history of price changes. See SalesProfitReport.
 *
 * Profit needs view_profit and cost needs view_cost_price (Visibility); staff
 * limited to some branches only ever see those branches.
 */
class SalesAndProfit extends Page
{
    use InteractsWithForms;

    public const TABS = ['products' => 'By product', 'sales' => 'By sale', 'price_check' => 'Price check', 'price_changes' => 'Price changes'];

    public const PER_PAGE = 50;

    public const PRESETS = ['today' => 'Today', 'yesterday' => 'Yesterday', 'this_week' => 'This week', 'this_month' => 'This month', 'custom' => 'Custom range'];

    public const PAYMENT_METHODS = ['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'split' => 'Split', 'debt' => 'On credit'];

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-scale';

    protected static string|null|UnitEnum $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'Sales & Profit';

    protected static ?string $title = 'Sales & Profit';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.vendor.pages.sales-and-profit';

    /** @var array<string, mixed> */
    public ?array $filters = [];

    #[Url]
    public string $tab = 'products';

    #[Url]
    public ?string $status = null;

    public bool $lossOnly = false;

    public string $search = '';

    public string $sort = 'profit';

    public string $dir = 'asc';

    public int $pageNo = 1;

    public ?int $drillProduct = null;

    public ?string $drillUnit = null;

    public int $drillPage = 1;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $vendor = filament()->getTenant();

        return $vendor && $user && (
            $user->isSuperAdmin()
            || $vendor->isOwner($user)
            || $user->hasVendorPermission($vendor->id, 'view_inventory_reports')
        );
    }

    public function mount(): void
    {
        $this->form->fill(['preset' => 'today']);

        if (! array_key_exists($this->tab, self::TABS) || ! $this->tabAllowed($this->tab)) {
            $this->tab = 'products';
        }

        if ($this->status !== null && ! in_array($this->status, SalesProfitReport::STATUSES, true)) {
            $this->status = null;
        }
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->statePath('filters')
            ->components([
                // The date is what everyone changes, so it stays in view; the
                // rest fold away, which on a phone keeps the figures on the
                // first screen.
                Grid::make(['default' => 2, 'lg' => 4])
                    ->schema([
                        Select::make('preset')->label('Date')
                            ->options(self::PRESETS)->default('today')->selectablePlaceholder(false)->live()
                            ->columnSpan(['default' => 2, 'lg' => 1]),
                        DatePicker::make('from')->label('From')->maxDate(now())->live()
                            ->visible(fn (Get $get) => $get('preset') === 'custom'),
                        DatePicker::make('to')->label('To')->maxDate(now())->live()
                            ->visible(fn (Get $get) => $get('preset') === 'custom'),
                    ]),
                Section::make('More filters')
                    ->description(fn () => $this->activeFiltersLabel())
                    ->collapsible()
                    ->collapsed()
                    ->compact()
                    ->schema([
                        TimePicker::make('time_from')->label('From time')->seconds(false)->live(onBlur: true),
                        TimePicker::make('time_to')->label('To time')->seconds(false)->live(onBlur: true),
                        Select::make('store')->label('Branch')->placeholder('All branches')
                            ->options(fn () => $this->storeOptions())->live()
                            ->visible(fn () => count($this->storeOptions()) > 1),
                        Select::make('cashier')->label('Cashier')->placeholder('Everyone')
                            ->options(fn () => $this->cashierOptions())->searchable()->live(),
                        Select::make('category')->label('Category')->placeholder('All categories')
                            ->options(fn () => $this->categoryOptions())->searchable()->live(),
                        Select::make('unit')->label('Unit sold')->placeholder('Any unit')
                            ->options(fn () => $this->unitOptions())->searchable()->live(),
                        Select::make('payment')->label('Payment')->placeholder('Any payment')
                            ->options(self::PAYMENT_METHODS)->live(),
                        Select::make('channel')->label('Channel')->placeholder('Shop and online')
                            ->options(SalesProfitFilters::CHANNELS)->live()
                            ->visible(fn () => $this->seesAllBranches()),
                    ])
                    ->columns(['default' => 2, 'lg' => 4]),
            ]);
    }

    public function updatedFilters(): void
    {
        $this->resetPages();
    }

    /** "2 in use" under More filters, so a folded filter is never forgotten. */
    private function activeFiltersLabel(): string
    {
        $f = $this->filters ?? [];
        $count = collect(['time_from', 'time_to', 'store', 'cashier', 'category', 'unit', 'payment', 'channel'])
            ->filter(fn ($key) => filled($f[$key] ?? null))
            ->count();

        return $count === 0 ? 'Time, branch, cashier, category, unit, payment' : $count.' in use';
    }

    /** The sort picker shown on phones, where there are no column headers to tap. */
    public function setSort(string $value): void
    {
        [$column, $dir] = array_pad(explode(':', $value, 2), 2, 'asc');
        $allowed = $this->tab === 'sales' ? SalesProfitReport::SALE_SORTS : SalesProfitReport::PRODUCT_SORTS;

        if (in_array($column, $allowed, true)) {
            $this->sort = $column;
            $this->dir = $dir === 'desc' ? 'desc' : 'asc';
            $this->resetPages();
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPages();
    }

    // ── Actions from the view ────────────────────────────────────────

    public function setTab(string $tab): void
    {
        if (array_key_exists($tab, self::TABS) && $this->tabAllowed($tab)) {
            $this->tab = $tab;
            $this->sort = $tab === 'sales' ? 'sold_at' : 'profit';
            $this->dir = $tab === 'sales' ? 'desc' : 'asc';
            $this->closeDrill();
            $this->resetPages();
        }
    }

    /** A chip, or a summary tile: shows only that kind of product row. */
    public function setStatus(?string $status): void
    {
        $this->status = in_array($status, SalesProfitReport::STATUSES, true) ? $status : null;
        $this->tab = 'products';
        $this->closeDrill();
        $this->resetPages();
    }

    public function toggleLossOnly(): void
    {
        $this->lossOnly = ! $this->lossOnly;
        $this->resetPages();
    }

    public function sortBy(string $column): void
    {
        $allowed = $this->tab === 'sales' ? SalesProfitReport::SALE_SORTS : SalesProfitReport::PRODUCT_SORTS;

        if (! in_array($column, $allowed, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPages();
    }

    public function drill(int $productId, string $unit): void
    {
        $this->drillProduct = $productId;
        $this->drillUnit = $unit;
        $this->drillPage = 1;
    }

    public function closeDrill(): void
    {
        $this->drillProduct = null;
        $this->drillUnit = null;
        $this->drillPage = 1;
    }

    public function goToPage(int $page): void
    {
        $this->pageNo = max(1, $page);
    }

    public function goToDrillPage(int $page): void
    {
        $this->drillPage = max(1, $page);
    }

    public function export(string $format): StreamedResponse
    {
        $tab = $this->tabAllowed($this->tab) ? $this->tab : 'products';
        $vendor = $this->vendor();

        return (new SalesProfitExport($this->report(), $this->seesCost(), $this->seesProfit()))->download(
            $tab,
            $format,
            sprintf('sales-profit-%s-%s-%s', $vendor->slug, str_replace('_', '-', $tab), now(config('reporting.timezone'))->format('Ymd-Hi')),
            ['status' => $this->status, 'sort' => $this->sort, 'dir' => $this->dir, 'loss_only' => $this->lossOnly],
        );
    }

    // ── What the view renders ────────────────────────────────────────

    public function getViewData(): array
    {
        $report = $this->report();
        $seesProfit = $this->seesProfit();
        $seesCost = $this->seesCost();

        $data = [
            'tabs'       => collect(self::TABS)->filter(fn ($label, $key) => $this->tabAllowed($key))->all(),
            'seesProfit' => $seesProfit,
            'seesCost'   => $seesCost,
            'summary'    => $report->summary(),
            'period'     => $this->periodLabel(),
            'lowMargin'  => $this->lowMargin(),
            'rows'       => null,
            'counts'     => null,
            'cashiers'   => [],
            'drill'      => null,
            'flags'      => [],
            'editable'   => [],
        ];

        if ($this->tab === 'products') {
            $status = $seesProfit ? $this->status : null;
            $sort = ! $seesProfit && in_array($this->sort, ['profit', 'margin', 'cost', 'avg_cost'], true) ? 'sales' : $this->sort;
            $dir = $sort !== $this->sort ? 'desc' : $this->dir;

            $data['rows'] = SalesProfitReport::paginate($report->productsQuery($status, $sort, $dir), self::PER_PAGE, $this->pageNo);
            $data['counts'] = $seesProfit ? $report->statusCounts() : null;

            if ($this->drillProduct !== null && $this->drillUnit !== null) {
                $lines = SalesProfitReport::paginate($report->productLines($this->drillProduct, $this->drillUnit), self::PER_PAGE, $this->drillPage);
                $data['drill'] = $lines;
                $data['cashiers'] = SalesProfitReport::cashierNames($lines->items());
            }
        } elseif ($this->tab === 'sales') {
            $rows = SalesProfitReport::paginate($report->salesQuery($this->lossOnly && $seesProfit, $this->sort, $this->dir), self::PER_PAGE, $this->pageNo);
            $data['rows'] = $rows;
            $data['cashiers'] = SalesProfitReport::cashierNames($rows->items());
        } elseif ($this->tab === 'price_check') {
            $all = $report->priceCheck();
            $page = $all->forPage($this->pageNo, self::PER_PAGE)->values();
            $data['rows'] = new LengthAwarePaginator($page, $all->count(), self::PER_PAGE, $this->pageNo);
            $data['editable'] = $this->editableProducts($page->pluck('product_id'));
        } else {
            $rows = $report->priceChangesQuery()->paginate(self::PER_PAGE, ['*'], 'p', $this->pageNo);
            $data['rows'] = $rows;
            $data['flags'] = $seesCost ? $report->unchangedAfterCostRise($rows->items()) : [];
        }

        return $data;
    }

    // ── Building the report ──────────────────────────────────────────

    public function report(): SalesProfitReport
    {
        return new SalesProfitReport($this->filtersObject());
    }

    public function filtersObject(): SalesProfitFilters
    {
        $f = $this->filters ?? [];
        $vendor = $this->vendor();
        [$from, $to] = $this->range();

        $store = isset($f['store']) && $f['store'] !== '' ? (int) $f['store'] : null;
        $store = $store !== null && array_key_exists($store, $this->storeOptions()) ? $store : null;

        $allBranches = $this->seesAllBranches();

        return new SalesProfitFilters(
            vendorId: $vendor->id,
            from: $from,
            to: $to,
            storeIds: $allBranches ? null : array_keys($this->storeOptions()),
            includeOnline: $allBranches,
            timeFrom: self::time($f['time_from'] ?? null),
            timeTo: self::time($f['time_to'] ?? null),
            storeId: $store,
            cashierId: filled($f['cashier'] ?? null) ? (int) $f['cashier'] : null,
            categoryId: filled($f['category'] ?? null) ? (int) $f['category'] : null,
            unit: filled($f['unit'] ?? null) ? (string) $f['unit'] : null,
            paymentMethod: filled($f['payment'] ?? null) ? (string) $f['payment'] : null,
            channel: filled($f['channel'] ?? null) && $allBranches ? (string) $f['channel'] : null,
            search: $this->search,
            lowMargin: $this->lowMargin(),
        );
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(): array
    {
        $f = $this->filters ?? [];
        $preset = array_key_exists($f['preset'] ?? '', self::PRESETS) ? $f['preset'] : 'today';
        $period = ReportPeriod::fromFilters(['preset' => $preset, 'from' => $f['from'] ?? null, 'to' => $f['to'] ?? null]);

        return [CarbonImmutable::instance($period->from), CarbonImmutable::instance($period->to)];
    }

    private function periodLabel(): string
    {
        [$from, $to] = $this->range();
        $tz = config('reporting.timezone', 'Africa/Lagos');
        $a = $from->setTimezone($tz);
        $b = $to->setTimezone($tz);

        return $a->isSameDay($b) ? $a->format('D j M Y') : $a->format('j M').' – '.$b->format('j M Y');
    }

    private function vendor(): Vendor
    {
        return filament()->getTenant();
    }

    private function seesProfit(): bool
    {
        return Visibility::profit();
    }

    private function seesCost(): bool
    {
        return Visibility::cost();
    }

    private function seesAllBranches(): bool
    {
        return Visibility::allBranches($this->vendor(), auth()->user());
    }

    private function tabAllowed(string $tab): bool
    {
        // Both are about cost: what a product costs now, and how it changed.
        return in_array($tab, ['price_check'], true) ? $this->seesCost() : true;
    }

    private function lowMargin(): float
    {
        return (float) ($this->vendor()->low_margin_percent ?? 5);
    }

    private function resetPages(): void
    {
        $this->pageNo = 1;
        $this->drillPage = 1;
    }

    private static function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{2}):(\d{2})/', $value, $m) ? "{$m[1]}:{$m[2]}" : null;
    }

    // ── Filter options ───────────────────────────────────────────────

    /** @return array<int, string> */
    private function storeOptions(): array
    {
        return once(fn () => Visibility::reportStores($this->vendor(), auth()->user())->pluck('name', 'id')->all());
    }

    /** @return array<int, string> */
    private function cashierOptions(): array
    {
        return once(function () {
            $ids = PosSale::query()->where('vendor_id', $this->vendor()->id)
                ->whereNotNull('cashier_id')->distinct()->pluck('cashier_id');

            return User::whereIn('id', $ids)->orderBy('name')->pluck('name', 'id')->all();
        });
    }

    /** @return array<int, string> */
    private function categoryOptions(): array
    {
        return once(fn () => Category::query()
            ->whereIn('id', Product::query()->where('vendor_id', $this->vendor()->id)->whereNotNull('category_id')->distinct()->select('category_id'))
            ->orderBy('name')->pluck('name', 'id')->all());
    }

    /** @return array<string, string> */
    private function unitOptions(): array
    {
        return once(function () {
            $vendorId = $this->vendor()->id;
            $names = Product::query()->where('vendor_id', $vendorId)->whereNotNull('base_unit')->distinct()->pluck('base_unit')
                ->merge(ProductUnit::query()->where('vendor_id', $vendorId)->distinct()->pluck('name'))
                ->push('Piece')
                ->map(fn ($n) => trim((string) $n))->filter()->unique()->sort()->values();

            return $names->mapWithKeys(fn ($n) => [$n => $n])->all();
        });
    }

    /** @return array<int, bool> product id → may this user open its edit page */
    private function editableProducts($ids): array
    {
        return Product::query()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (Product $p) => [$p->id => ProductResource::canEdit($p)])
            ->all();
    }
}

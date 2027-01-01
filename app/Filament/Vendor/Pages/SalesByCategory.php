<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Pages;

use App\Models\Category;
use App\Models\Vendor;
use App\Services\Reporting\CategoryReport;
use App\Services\Reporting\ReportPeriod;
use App\Services\Reporting\SalesProfit\SalesProfitFilters;
use App\Support\Visibility;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * Reports → By category. Each of the shop's categories: what it sold, what it
 * earned, its share of the shop's sales, and the stock it holds now. Tap a
 * category to see its products. See CategoryReport.
 *
 * Who sees what follows Visibility: sales and share need view_sales_totals,
 * cost and profit need view_cost_price / view_profit, stock value needs
 * view_stock_value and cost prices. Staff limited to some branches only see
 * those branches.
 */
class SalesByCategory extends Page
{
    use InteractsWithForms;

    public const PRESETS = ['today' => 'Today', 'yesterday' => 'Yesterday', 'this_week' => 'This week', 'this_month' => 'This month', 'custom' => 'Custom range'];

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-tag';

    protected static string|null|UnitEnum $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'By category';

    protected static ?string $title = 'Sales by category';

    protected static ?string $slug = 'sales-by-category';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.vendor.pages.sales-by-category';

    /** @var array<string, mixed> */
    public ?array $filters = [];

    /** The category whose products are open below the table; null when none. */
    public ?int $drillCategory = null;

    /** Only the products filed straight under it, not its sub-categories'. */
    public bool $drillOnly = false;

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
        $this->form->fill(['preset' => 'this_month']);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->statePath('filters')
            ->components([
                Grid::make(['default' => 2, 'lg' => 4])->schema([
                    Select::make('preset')->label('Date')
                        ->options(self::PRESETS)->default('this_month')->selectablePlaceholder(false)->live()
                        ->columnSpan(['default' => 2, 'lg' => 1]),
                    DatePicker::make('from')->label('From')->maxDate(now())->live()
                        ->visible(fn (Get $get) => $get('preset') === 'custom'),
                    DatePicker::make('to')->label('To')->maxDate(now())->live()
                        ->visible(fn (Get $get) => $get('preset') === 'custom'),
                    Select::make('store')->label('Branch')->placeholder('All branches')
                        ->options(fn () => $this->storeOptions())->live()
                        ->visible(fn () => count($this->storeOptions()) > 1)
                        ->columnSpan(['default' => 2, 'lg' => 1]),
                ]),
            ]);
    }

    public function updatedFilters(): void
    {
        $this->drillCategory = null;
    }

    public function drill(int $categoryId, bool $only = false): void
    {
        $same = $this->drillCategory === $categoryId && $this->drillOnly === $only;

        $this->drillCategory = $same ? null : $categoryId;
        $this->drillOnly = $only;
    }

    public function closeDrill(): void
    {
        $this->drillCategory = null;
    }

    protected function getViewData(): array
    {
        $report = new CategoryReport($this->filtersObject());
        $built = $report->build();

        return [
            'rows' => $built['rows'],
            'totals' => $built['totals'],
            'period' => $this->periodLabel(),
            'drill' => $this->drillCategory === null ? null : $report->products($this->drillCategory, $this->drillOnly),
            'drillName' => $this->drillName($built['rows']),
            'sees' => [
                'sales' => Visibility::salesTotals(),
                'cost' => Visibility::cost(),
                'profit' => Visibility::profit(),
                'value' => Visibility::stockValue() && Visibility::cost(),
            ],
        ];
    }

    public function filtersObject(): SalesProfitFilters
    {
        $f = $this->filters ?? [];
        [$from, $to] = $this->range();

        $store = isset($f['store']) && $f['store'] !== '' ? (int) $f['store'] : null;
        $store = $store !== null && array_key_exists($store, $this->storeOptions()) ? $store : null;

        $allBranches = Visibility::allBranches($this->vendor(), auth()->user());

        return new SalesProfitFilters(
            vendorId: $this->vendor()->id,
            from: $from,
            to: $to,
            storeIds: $allBranches ? null : array_keys($this->storeOptions()),
            includeOnline: $allBranches,
            storeId: $store,
        );
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function drillName(array $rows): ?string
    {
        if ($this->drillCategory === null) {
            return null;
        }

        if ($this->drillCategory === CategoryReport::NONE) {
            return 'No category';
        }

        $name = Category::whereKey($this->drillCategory)->first()?->pathName();

        return $this->drillOnly ? $name.' (not in a sub-category)' : $name;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(): array
    {
        $f = $this->filters ?? [];
        $preset = array_key_exists($f['preset'] ?? '', self::PRESETS) ? $f['preset'] : 'this_month';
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

    /** @return array<int, string> */
    private function storeOptions(): array
    {
        return once(fn () => Visibility::reportStores($this->vendor(), auth()->user())->pluck('name', 'id')->all());
    }
}

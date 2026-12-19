<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Pages;

use App\Filament\Concerns\HandlesStatementCopies;
use App\Models\Store;
use App\Services\ActiveStore;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementHealthChecks;
use App\Services\Statements\StatementPeriod;
use App\Filament\Vendor\Resources\StockTakes\StockTakeResource;
use App\Services\StockTake\StockTakeAccess;
use App\Services\StockTake\StockTakeSchedules;
use App\Support\Pos\BusinessDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * The monthly store statement, as a live draft, for one of this business's
 * branches.
 *
 * Its own permission (view_monthly_statement): the statement carries profit,
 * cost of goods and the names of people who owe cash. The branch is checked
 * against the branches this user may work in every time the statement is built,
 * not only in the dropdown — a store id put into the page state by hand must
 * not reach a branch the user cannot see.
 *
 * Phase 4: anyone who may view it may download it as a PDF. Finalising (a
 * frozen copy), sending its link and revoking a link are for the owner and
 * the platform super admin only (StatementAccess); managers view only.
 */
class MonthlyStatement extends Page
{
    use HandlesStatementCopies;
    use InteractsWithForms;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static string|null|UnitEnum $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'Monthly Statement';

    protected static ?string $title = 'Monthly Statement';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.vendor.pages.monthly-statement';

    public ?array $filters = [];

    /** Built once per request: the view, the PDF and the Finalise modal all read it. */
    private ?array $built = null;

    private ?string $builtKey = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $vendor = filament()->getTenant();

        return $user !== null && $vendor !== null && (
            $user->isSuperAdmin()
            || $vendor->isOwner($user)
            || $user->hasVendorPermission($vendor->id, 'view_monthly_statement')
        );
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill([
            'store_id' => ActiveStore::currentId() ?? array_key_first($this->branchOptions()),
            'period_type' => 'month',
            // Last month by default: the statement is about a month that is over.
            'month' => BusinessDate::now()->startOfMonth()->subDay()->format('Y-m'),
        ]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->statePath('filters')
            ->components([
                Section::make()
                    ->schema([
                        Select::make('store_id')
                            ->label('Branch')
                            ->options(fn (): array => $this->branchOptions())
                            ->selectablePlaceholder(false)
                            ->live(),

                        Select::make('period_type')
                            ->label('Period')
                            ->options(['month' => 'A month', 'custom' => 'Custom range'])
                            ->selectablePlaceholder(false)
                            ->live(),

                        Select::make('month')
                            ->label('Month')
                            ->options(fn (): array => self::monthOptions())
                            ->selectablePlaceholder(false)
                            ->live()
                            ->visible(fn (Get $get): bool => $get('period_type') !== 'custom'),

                        DatePicker::make('from')
                            ->label('From')
                            ->live()
                            ->visible(fn (Get $get): bool => $get('period_type') === 'custom'),

                        DatePicker::make('to')
                            ->label('To')
                            ->live()
                            ->visible(fn (Get $get): bool => $get('period_type') === 'custom'),
                    ])
                    ->columns(['sm' => 2, 'lg' => 4]),
            ]);
    }

    /** @return array<int, string> branches this user may work in */
    public function branchOptions(): array
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        if (! $vendor || ! $user) {
            return [];
        }

        return ActiveStore::accessibleFor($vendor, $user)->pluck('name', 'id')->all();
    }

    /** The last 24 months, newest first, as "YYYY-MM" => "November 2026". */
    public static function monthOptions(): array
    {
        $options = [];
        $month = BusinessDate::now()->startOfMonth();

        for ($i = 0; $i < 24; $i++) {
            $options[$month->format('Y-m')] = $month->format('F Y');
            $month = $month->subDay()->startOfMonth();
        }

        return $options;
    }

    public function store(): ?Store
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();
        $storeId = (int) ($this->filters['store_id'] ?? 0);

        if (! $vendor || ! $user || ! $storeId) {
            return null;
        }

        $store = Store::where('vendor_id', $vendor->id)->find($storeId);

        return $store && ActiveStore::canAccess($vendor, $user, $store->id) ? $store : null;
    }

    public function period(): ?StatementPeriod
    {
        if (($this->filters['period_type'] ?? 'month') === 'custom') {
            return filled($this->filters['from'] ?? null) && filled($this->filters['to'] ?? null)
                ? StatementPeriod::custom((string) $this->filters['from'], (string) $this->filters['to'])
                : null;
        }

        $month = (string) ($this->filters['month'] ?? '');

        return array_key_exists($month, self::monthOptions()) ? StatementPeriod::month($month) : null;
    }

    /** @return array<string, mixed>|null */
    public function statement(): ?array
    {
        $store = $this->store();
        $period = $this->period();

        if (! $store || ! $period) {
            return null;
        }

        $key = $store->id.'|'.$period->fromDate.'|'.$period->toDate;

        if ($this->builtKey !== $key) {
            $this->built = app(MonthlyStatementBuilder::class)->build($store, $period);
            $this->builtKey = $key;
        }

        return $this->built;
    }

    /**
     * Data health's "Count these products" (Phase 5b), on the stock with no
     * movement record: 'count' for someone who runs stock takes at the
     * branch, 'turn_on' where the shop has Stock Take off, null otherwise
     * (nothing to count, or not theirs to start).
     */
    public function countFromHealth(): ?string
    {
        $store = $this->store();
        $user = auth()->user();
        $check = collect($this->statement()['health'] ?? [])->firstWhere('key', 'unexplained_stock');

        if (! $store || ! $user || ! $check || (int) $check['count'] === 0) {
            return null;
        }

        if (! $store->vendor?->hasStockTake()) {
            return 'turn_on';
        }

        return StockTakeAccess::canAct($user, (int) $store->vendor_id, (int) $store->id) ? 'count' : null;
    }

    public function countUnexplained(): void
    {
        $store = $this->store();

        if (! $store || $this->countFromHealth() !== 'count') {
            Notification::make()->title('Not done')->body('You cannot start a count at this branch.')->danger()->send();

            return;
        }

        $ids = app(StatementHealthChecks::class)->unexplainedProductIds($store);

        if ($ids === []) {
            Notification::make()->title('Nothing to count')->body('Every product here is explained or confirmed already.')->success()->send();

            return;
        }

        $done = app(StockTakeSchedules::class)->countNow($store, auth()->user(), $ids, 'Stock with no record');
        $stockTake = $done['stock_take'];

        Notification::make()
            ->title($done['products_added'] > 0
                ? "{$done['products_added']} product(s) added to {$stockTake->name}"
                : 'Already being counted')
            ->body($done['products_added'] > 0
                ? 'Anyone who counts at '.$store->name.' can pick them up. As each count is approved, the warning clears for that product.'
                : 'Every one of them is already counted or on a task in '.$stockTake->name.'.')
            ->actions([
                Action::make('open')->label('Open the count')->url(StockTakeResource::openUrl($stockTake)),
            ])
            ->success()
            ->send();

        $this->built = null;
        $this->builtKey = null;
    }

    /** A finalised copy or a link of this business, at a branch this user may see. */
    protected function mayReach(int $vendorId, int $storeId): bool
    {
        $vendor = filament()->getTenant();

        return $vendor !== null && (int) $vendor->id === $vendorId
            && ActiveStore::canAccess($vendor, auth()->user(), $storeId);
    }
}

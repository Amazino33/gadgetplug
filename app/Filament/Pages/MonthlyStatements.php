<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\HandlesStatementCopies;
use App\Filament\Vendor\Pages\MonthlyStatement;
use App\Models\Store;
use App\Models\Vendor;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementPeriod;
use App\Support\Pos\BusinessDate;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * The monthly store statement for any business and branch, for platform staff
 * reviewing a statement before it goes to the vendor. Super admins only.
 *
 * Phase 4: GadgetPlug finalises the statement and sends it to the vendor from
 * here (HandlesStatementCopies); the copy records it was finalised by
 * GadgetPlug admin.
 */
class MonthlyStatements extends Page
{
    use HandlesStatementCopies;
    use InteractsWithForms;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static string|null|UnitEnum $navigationGroup = 'Marketplace';

    protected static ?string $navigationLabel = 'Monthly Statements';

    protected static ?string $title = 'Monthly Statements';

    protected string $view = 'filament.admin.pages.monthly-statements';

    public ?array $filters = [];

    /** Built once per request: the view, the PDF and the Finalise modal all read it. */
    private ?array $built = null;

    private ?string $builtKey = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $this->form->fill([
            'period_type' => 'month',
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
                        Select::make('vendor_id')
                            ->label('Business')
                            ->options(fn (): array => Vendor::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('store_id', null)),

                        Select::make('store_id')
                            ->label('Branch')
                            ->options(fn (Get $get): array => $get('vendor_id')
                                ? Store::where('vendor_id', (int) $get('vendor_id'))->orderByDesc('is_default')->orderBy('name')->pluck('name', 'id')->all()
                                : [])
                            ->live(),

                        Select::make('period_type')
                            ->label('Period')
                            ->options(['month' => 'A month', 'custom' => 'Custom range'])
                            ->selectablePlaceholder(false)
                            ->live(),

                        Select::make('month')
                            ->label('Month')
                            ->options(fn (): array => MonthlyStatement::monthOptions())
                            ->selectablePlaceholder(false)
                            ->live()
                            ->visible(fn (Get $get): bool => $get('period_type') !== 'custom'),

                        DatePicker::make('from')->label('From')->live()
                            ->visible(fn (Get $get): bool => $get('period_type') === 'custom'),

                        DatePicker::make('to')->label('To')->live()
                            ->visible(fn (Get $get): bool => $get('period_type') === 'custom'),
                    ])
                    ->columns(['sm' => 2, 'lg' => 5]),
            ]);
    }

    public function store(): ?Store
    {
        $vendorId = (int) ($this->filters['vendor_id'] ?? 0);
        $storeId = (int) ($this->filters['store_id'] ?? 0);

        return $vendorId && $storeId ? Store::where('vendor_id', $vendorId)->find($storeId) : null;
    }

    public function period(): ?StatementPeriod
    {
        if (($this->filters['period_type'] ?? 'month') === 'custom') {
            return filled($this->filters['from'] ?? null) && filled($this->filters['to'] ?? null)
                ? StatementPeriod::custom((string) $this->filters['from'], (string) $this->filters['to'])
                : null;
        }

        $month = (string) ($this->filters['month'] ?? '');

        return array_key_exists($month, MonthlyStatement::monthOptions()) ? StatementPeriod::month($month) : null;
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

    protected function mayReach(int $vendorId, int $storeId): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }
}

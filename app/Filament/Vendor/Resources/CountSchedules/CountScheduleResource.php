<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Resources\CountSchedules;

use App\Filament\Vendor\Resources\CountSchedules\Pages\ManageCountSchedules;
use App\Models\Aisle;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockTakeSchedule;
use App\Services\ActiveStore;
use App\Services\StockTake\StockTakeAccess;
use App\Support\Pos\BusinessDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Count schedules (Phase 5): recurring counts at the active branch. What to
 * count (everything, chosen products, aisles or categories), how often, how
 * many days the staff get, and whether the dearest products come first.
 * StockTakeSchedules runs them.
 *
 * Its own permission (manage_count_schedules) on top of running stock takes
 * at the branch.
 */
class CountScheduleResource extends Resource
{
    protected static ?string $model = StockTakeSchedule::class;

    protected static ?string $tenantOwnershipRelationshipName = 'vendor';

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-calendar-days';

    protected static string|null|UnitEnum $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Count schedules';

    protected static ?string $modelLabel = 'count schedule';

    protected static ?int $navigationSort = 6;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $vendor = filament()->getTenant();
        $storeId = ActiveStore::currentId();

        return $user && $vendor && $storeId
            && StockTakeAccess::canManage($user, (int) $vendor->id, (int) $storeId)
            && ($user->isSuperAdmin() || $user->hasVendorPermission($vendor->id, 'manage_count_schedules'));
    }

    public static function canCreate(): bool
    {
        return static::canAccess();
    }

    public static function canEdit($record): bool
    {
        return static::canAccess() && (int) $record->store_id === (int) ActiveStore::currentId();
    }

    public static function canDelete($record): bool
    {
        return static::canEdit($record);
    }

    /** This shop's schedules at the active branch. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('store_id', ActiveStore::currentId());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Name')
                ->placeholder('Phones every week')
                ->required()
                ->maxLength(80),

            Grid::make(2)->schema([
                Select::make('scope')
                    ->label('What to count')
                    ->options(StockTakeSchedule::SCOPES)
                    ->default(StockTakeSchedule::SCOPE_EVERYTHING)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),

                Select::make('scope_ids')
                    ->label('Products')
                    ->multiple()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Product::query()
                        ->where('vendor_id', filament()->getTenant()?->id)
                        ->whereNull('source_product_id')
                        ->where(fn ($query) => $query->where('is_service', false)->orWhereNull('is_service'))
                        ->where('name', 'like', '%'.$search.'%')
                        ->orderBy('name')
                        ->limit(30)
                        ->pluck('name', 'id')
                        ->all())
                    ->getOptionLabelsUsing(fn (array $values): array => Product::query()
                        ->where('vendor_id', filament()->getTenant()?->id)
                        ->whereIn('id', $values)
                        ->pluck('name', 'id')
                        ->all())
                    ->required()
                    ->visible(fn (Get $get): bool => $get('scope') === StockTakeSchedule::SCOPE_PRODUCTS),

                Select::make('scope_ids')
                    ->label('Aisles')
                    ->multiple()
                    ->options(fn (): array => Aisle::query()
                        ->where('store_id', ActiveStore::currentId())
                        ->active()
                        ->listed()
                        ->ordered()
                        ->get()
                        ->mapWithKeys(fn (Aisle $aisle) => [$aisle->id => $aisle->label()])
                        ->all())
                    ->required()
                    ->visible(fn (Get $get): bool => $get('scope') === StockTakeSchedule::SCOPE_AISLES),

                Select::make('scope_ids')
                    ->label('Categories')
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => Category::query()
                        ->whereIn('id', Product::query()->where('vendor_id', filament()->getTenant()?->id)->select('category_id'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->required()
                    ->visible(fn (Get $get): bool => $get('scope') === StockTakeSchedule::SCOPE_CATEGORIES),
            ]),

            Grid::make(2)->schema([
                Select::make('frequency')
                    ->label('How often')
                    ->options(StockTakeSchedule::FREQUENCIES)
                    ->default(StockTakeSchedule::WEEKLY)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),

                Select::make('weekday')
                    ->label('On')
                    ->options([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'])
                    ->default(1)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('frequency') === StockTakeSchedule::WEEKLY),

                TextInput::make('month_day')
                    ->label('On day of the month')
                    ->helperText('1–31. In a shorter month, its last day.')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(31)
                    ->default(1)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('frequency') === StockTakeSchedule::MONTHLY),

                TextInput::make('interval_days')
                    ->label('Every how many days')
                    ->integer()
                    ->minValue(2)
                    ->maxValue(90)
                    ->default(3)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('frequency') === StockTakeSchedule::EVERY_N_DAYS),
            ]),

            Grid::make(2)->schema([
                DatePicker::make('starts_on')
                    ->label('Starting')
                    ->default(fn () => BusinessDate::today())
                    ->required(),

                TextInput::make('window_days')
                    ->label('Days to finish')
                    ->helperText('How many days the staff get for each count. The daily target spreads it over these days.')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(31)
                    ->default(3)
                    ->required(),
            ]),

            TextInput::make('task_size')
                ->label('Products per task')
                ->helperText('Each count is split into tasks of this many products. Smaller tasks let more people count at once.')
                ->integer()
                ->minValue(5)
                ->maxValue(200)
                ->default(StockTakeSchedule::DEFAULT_TASK_SIZE)
                ->required(),

            Toggle::make('high_value_first')
                ->label('Dearest products first')
                ->helperText('Lists the products by price, highest first, so the valuable stock is counted early.'),

            Toggle::make('is_paused')
                ->label('Paused')
                ->helperText('A paused schedule makes no counts until it is turned back on.')
                ->visibleOn('edit'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Name')->weight('bold')->searchable(),
                TextColumn::make('scope')
                    ->label('Counts')
                    ->formatStateUsing(fn (StockTakeSchedule $record) => StockTakeSchedule::SCOPES[$record->scope]
                        .($record->scope !== StockTakeSchedule::SCOPE_EVERYTHING ? ' ('.count($record->scope_ids ?? []).')' : '')),
                TextColumn::make('frequency')
                    ->label('When')
                    ->formatStateUsing(fn (StockTakeSchedule $record) => $record->describe()),
                IconColumn::make('high_value_first')->label('Dearest first')->boolean(),
                TextColumn::make('is_paused')
                    ->label('')
                    ->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Paused' : 'On')
                    ->color(fn (bool $state) => $state ? 'gray' : 'success'),
                TextColumn::make('runs_max_run_on')
                    ->label('Last ran')
                    ->max('runs', 'run_on')
                    ->date('D j M')
                    ->placeholder('Not yet'),
            ])
            ->recordActions([
                Action::make('pause')
                    ->label(fn (StockTakeSchedule $record) => $record->is_paused ? 'Turn on' : 'Pause')
                    ->icon(fn (StockTakeSchedule $record) => $record->is_paused ? 'heroicon-o-play' : 'heroicon-o-pause')
                    ->color('gray')
                    ->visible(fn (StockTakeSchedule $record) => static::canEdit($record))
                    // Turned back on: nothing from while it was paused is caught up.
                    ->action(fn (StockTakeSchedule $record) => $record->update(array_filter([
                        'is_paused' => ! $record->is_paused,
                        'counts_from' => $record->is_paused ? BusinessDate::today() : null,
                        'updated_by' => auth()->id(),
                    ], fn ($value) => $value !== null))),
                EditAction::make()
                    ->mutateDataUsing(fn (array $data) => static::clean($data) + ['updated_by' => auth()->id(), 'counts_from' => BusinessDate::today()]),
                DeleteAction::make()
                    ->modalDescription('It makes no more counts. Counts it already made are kept.'),
            ])
            ->emptyStateHeading('No count schedules yet')
            ->emptyStateDescription('Set one up to have counts made for this branch automatically, for example phones every Monday with 2 days to finish.');
    }

    /**
     * Keep only the fields the chosen frequency and scope use.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function clean(array $data): array
    {
        $frequency = $data['frequency'] ?? null;

        $data['weekday'] = $frequency === StockTakeSchedule::WEEKLY ? (int) ($data['weekday'] ?? 1) : null;
        $data['month_day'] = $frequency === StockTakeSchedule::MONTHLY ? (int) ($data['month_day'] ?? 1) : null;
        $data['interval_days'] = $frequency === StockTakeSchedule::EVERY_N_DAYS ? (int) ($data['interval_days'] ?? 2) : null;
        $data['scope_ids'] = ($data['scope'] ?? null) === StockTakeSchedule::SCOPE_EVERYTHING
            ? null
            : array_values(array_map('intval', (array) ($data['scope_ids'] ?? [])));

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCountSchedules::route('/'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Resources\ApprovedAdjustments;

use App\Filament\Vendor\Resources\ApprovedAdjustments\Pages\ListApprovedAdjustments;
use App\Models\StockTakeResult;
use App\Services\ActiveStore;
use App\Support\Pos\BusinessDate;
use App\Support\Quantity;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Approved adjustments (Phase 5b): every count result that changed stock,
 * with who counted it, who recounted it, who approved it and why. The owner
 * sees everything here, whoever approved it.
 *
 * Its own permission (view_approved_adjustments), on no default role: the
 * owner's until they give it to someone. Scoped to the branches the user may
 * work in, in the query itself. Read only.
 */
class ApprovedAdjustmentResource extends Resource
{
    protected static ?string $model = StockTakeResult::class;

    protected static ?string $tenantOwnershipRelationshipName = 'vendor';

    protected static ?string $slug = 'approved-adjustments';

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static string|null|UnitEnum $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Approved adjustments';

    protected static ?string $modelLabel = 'approved adjustment';

    protected static ?int $navigationSort = 7;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $vendor = filament()->getTenant();

        return $user !== null && $vendor !== null && $vendor->hasStockTake() && (
            $user->isSuperAdmin()
            || $vendor->isOwner($user)
            || $user->hasVendorPermission($vendor->id, 'view_approved_adjustments')
        );
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->where('status', StockTakeResult::STATUS_APPROVED)
            ->with([
                'product:id,name,base_unit',
                'store:id,name',
                'approver:id,name',
                'task.assignee:id,name',
                'recountOf.task.assignee:id,name',
                'recountResult.task.assignee:id,name',
            ]);
        $user = auth()->user();
        $vendor = filament()->getTenant();

        if (! $user || ! $vendor) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin() || $vendor->isOwner($user)) {
            return $query;
        }

        return $query->whereIn('store_id', ActiveStore::accessibleFor($vendor, $user)->pluck('id'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('approved_at', 'desc')
            ->columns([
                TextColumn::make('approved_at')
                    ->label('Approved')
                    ->formatStateUsing(fn ($state) => $state?->timezone(BusinessDate::timezone())->format('D j M Y, g:ia'))
                    ->sortable(),
                TextColumn::make('store.name')
                    ->label('Branch')
                    ->toggleable(),
                TextColumn::make('product.name')
                    ->label('Product')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('applied_adjustment_qty')
                    ->label('Difference')
                    ->formatStateUsing(fn ($state, StockTakeResult $r) => ((float) $state > 0 ? '+' : '').Quantity::format($state ?? 0).' '.strtolower($r->product?->base_unit ?: 'piece'))
                    ->color(fn ($state) => (float) $state < 0 ? 'danger' : ((float) $state > 0 ? 'success' : null)),
                TextColumn::make('value')
                    ->label('Value')
                    ->state(fn (StockTakeResult $r) => self::value($r))
                    ->formatStateUsing(fn ($state) => $state === null ? 'no cost price' : self::naira($state))
                    ->alignEnd(),
                TextColumn::make('writeoff_value')
                    ->label('Written off')
                    ->formatStateUsing(fn ($state) => $state ? self::naira((float) $state) : '—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('counter')
                    ->label('Counted by')
                    ->state(fn (StockTakeResult $r) => ($r->recount_of_id ? $r->recountOf?->task?->assignee?->name : $r->task?->assignee?->name) ?? '—'),
                TextColumn::make('recounter')
                    ->label('Recounted by')
                    ->state(fn (StockTakeResult $r) => ($r->recount_of_id ? $r->task?->assignee?->name : $r->recountResult?->task?->assignee?->name) ?? '—'),
                TextColumn::make('approver.name')
                    ->label('Approved by')
                    ->description(fn (StockTakeResult $r) => $r->decided_own_count ? 'approved own count' : null)
                    ->color(fn (StockTakeResult $r) => $r->decided_own_count ? 'danger' : null),
                TextColumn::make('override_note')
                    ->label('Note')
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('store_id')
                    ->label('Branch')
                    ->options(fn () => ActiveStore::accessibleFor(filament()->getTenant(), auth()->user())->pluck('name', 'id')->all()),
                Filter::make('approved_between')
                    ->schema([
                        DatePicker::make('from')->label('Approved from'),
                        DatePicker::make('until')->label('Approved until'),
                    ])
                    ->query(function (Builder $query, array $data) {
                        if (filled($data['from'] ?? null)) {
                            $query->where('approved_at', '>=', BusinessDate::boundsFor((string) $data['from'])[0]);
                        }

                        if (filled($data['until'] ?? null)) {
                            $query->where('approved_at', '<=', BusinessDate::boundsFor((string) $data['until'])[1]);
                        }
                    }),
                TernaryFilter::make('decided_own_count')
                    ->label('Approved own count'),
                TernaryFilter::make('direction')
                    ->label('Shortfall or overage')
                    ->trueLabel('Shortfalls')
                    ->falseLabel('Overages')
                    ->queries(
                        true: fn (Builder $query) => $query->where('applied_adjustment_qty', '<', 0),
                        false: fn (Builder $query) => $query->where('applied_adjustment_qty', '>', 0),
                        blank: fn (Builder $query) => $query,
                    ),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    /** What the approval moved, at the count's cost. Null with no cost price. */
    public static function value(StockTakeResult $r): ?float
    {
        return $r->unit_cost === null ? null : round((float) ($r->applied_adjustment_qty ?? 0) * (float) $r->unit_cost, 2);
    }

    private static function naira(float $amount): string
    {
        return ($amount < 0 ? '−' : '').'₦'.number_format(abs($amount), 2);
    }

    public static function getPages(): array
    {
        return ['index' => ListApprovedAdjustments::route('/')];
    }
}

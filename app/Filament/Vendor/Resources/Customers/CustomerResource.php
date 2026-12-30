<?php

namespace App\Filament\Vendor\Resources\Customers;

use App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource;
use App\Models\PosCustomer;
use App\Services\Customers\CustomerStats;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Every customer the shop has — added at the till, imported, or entered here —
 * with what each has spent, how often they come and what they owe.
 *
 * None of those figures is stored: CustomerStats works them out from the sales
 * and the debt ledger every time, so they cannot drift from the receipts.
 */
class CustomerResource extends Resource
{
    protected static ?string $model = PosCustomer::class;

    protected static ?string $tenantOwnershipRelationshipName = 'vendor';

    protected static string|null|\BackedEnum $navigationIcon  = 'heroicon-o-users';
    protected static string|null|UnitEnum    $navigationGroup = 'Sales Point';
    protected static ?string                 $navigationLabel = 'Customers';
    protected static ?string                 $modelLabel      = 'customer';
    protected static ?int                    $navigationSort  = 2;

    /** Customers' contact details: the owner, store admins, and whoever chases debts. */
    public static function canAccess(): bool
    {
        return static::allowed(['edit_vendor', 'manage_customers', 'view_customer_debts']);
    }

    /** Adding and changing customers. */
    public static function canManage(): bool
    {
        return static::allowed(['edit_vendor', 'manage_customers']);
    }

    /** Deleting takes a customer out of every list and lookup, so it is its own permission. */
    public static function canDeleteCustomers(): bool
    {
        return static::allowed(['delete_customers']);
    }

    private static function allowed(array $permissions): bool
    {
        $user   = auth()->user();
        $vendor = filament()->getTenant();

        return $vendor && $user && (
            $user->isSuperAdmin()
            || $vendor->isOwner($user)
            || $user->hasVendorPermission($vendor->id, $permissions)
        );
    }

    public static function canCreate(): bool          { return static::canManage(); }
    public static function canEdit($record): bool     { return static::canManage(); }
    public static function canDelete($record): bool   { return static::canDeleteCustomers(); }
    public static function canRestore($record): bool  { return static::canDeleteCustomers(); }
    public static function canDeleteAny(): bool       { return false; }
    public static function canForceDelete($record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        // Scoped to the shop inside CustomerStats: this model is not wired into
        // the panel's automatic tenant scoping, and without it every shop's
        // customers would show here.
        return CustomerStats::query((int) filament()->getTenant()?->id);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->schema(static::formComponents());
    }

    /** Shared with the Edit button on the profile page. */
    public static function formComponents(): array
    {
        return [
            Section::make('Customer')->schema([
                TextInput::make('name')->required()->maxLength(100),
                TextInput::make('phone')
                    ->tel()
                    ->maxLength(20)
                    ->helperText('How they are found at the till. Any format works — 0803…, +234803… — it is saved as 0803….')
                    ->rule(fn (?PosCustomer $record) => function (string $attribute, $value, \Closure $fail) use ($record) {
                        if ($problem = PosCustomer::phoneProblem($value)) {
                            $fail($problem);

                            return;
                        }

                        // One record per number, however it is typed: the same
                        // person must not end up with two balances.
                        $other = PosCustomer::findByPhone((int) filament()->getTenant()?->id, $value, withTrashed: true);

                        if ($other && $other->id !== $record?->id) {
                            $fail($other->trashed()
                                ? "This number belongs to {$other->name}, who was deleted. Restore them from the Deleted filter instead."
                                : "This number already belongs to {$other->name}.");
                        }
                    }),
                TextInput::make('email')->email()->maxLength(100),
                TextInput::make('shop_location')->label('Shop / Area')->maxLength(255),
                TextInput::make('address')->maxLength(255)->columnSpanFull(),
                Textarea::make('notes')->rows(2)->columnSpanFull(),
                Toggle::make('is_active')
                    ->label('Show at the till')
                    ->helperText('Off hides them from the till\'s customer search. Nothing is lost.')
                    ->default(true),
            ])->columns(2),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn (PosCustomer $c) => collect([
                        $c->shop_location,
                        $c->is_active ? null : 'Hidden from the till',
                    ])->filter()->implode(' · ') ?: null),
                TextColumn::make('phone')
                    ->placeholder('—')
                    ->sortable()
                    // Searched in the form it is stored in, so "+234 803…"
                    // finds the customer saved as 0803….
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $digits = preg_replace('/\D/', '', $search);

                        if ($digits === '') {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->where('phone', 'like', "%{$digits}%")
                            ->orWhere('phone', PosCustomer::normalisePhone($search));
                    }),
                TextColumn::make('total_spent')
                    ->label('Total spent')
                    ->formatStateUsing(fn ($state) => '₦'.number_format((float) $state, 2))
                    ->sortable(),
                TextColumn::make('visits')
                    ->alignCenter()
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('last_visit_at')
                    ->label('Last visit')
                    ->since()
                    ->dateTimeTooltip('d M Y, H:i')
                    ->placeholder('Never')
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('points_balance')
                    ->label('Points')
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visibleFrom('lg'),
                TextColumn::make('amount_owed')
                    ->label('Owes')
                    ->sortable()
                    ->placeholder('—')
                    ->color(fn ($state) => (float) $state > 0 ? 'danger' : 'gray')
                    ->formatStateUsing(fn ($state) => (float) $state > 0 ? '₦'.number_format((float) $state, 2) : '—'),
                TextColumn::make('created_at')->label('Added')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Shown at the till'),
                TrashedFilter::make()->label('Deleted customers'),
            ])
            ->recordUrl(fn (PosCustomer $c) => $c->trashed() ? null : static::getUrl('view', ['record' => $c]))
            ->recordActions([
                EditAction::make(),
                // Collecting a debt lives on Customer Debts; this takes them there.
                Action::make('debt')
                    ->label('Debt')
                    ->icon('heroicon-o-banknotes')
                    ->color('danger')
                    ->url(fn (PosCustomer $c) => CustomerDebtResource::getUrl('view', ['record' => $c]))
                    ->visible(fn (PosCustomer $c) => (float) $c->amount_owed > 0 && CustomerDebtResource::canAccess()),
                static::deleteAction(DeleteAction::make()),
                RestoreAction::make(),
            ])
            ->defaultSort('total_spent', 'desc')
            ->emptyStateHeading('No customers yet')
            ->emptyStateDescription('Customers are added at the Sales Point, or import your existing list with "Import customers".');
    }

    /**
     * Deleting a customer who owes, or is owed, would take that balance out of
     * Customer Debts with them, so it is refused until the account is square.
     * Their sales stay, still naming them.
     */
    public static function deleteAction(DeleteAction $action): DeleteAction
    {
        return $action
            ->modalDescription('They disappear from this list and from the till. Their past sales are kept, and you can restore them later.')
            ->before(function (PosCustomer $record, DeleteAction $action) {
                $balance = (float) $record->ledgerEntries()->sum('amount');

                if (abs($balance) >= 0.01) {
                    Notification::make()
                        ->danger()
                        ->title("{$record->name} cannot be deleted yet")
                        ->body($balance > 0
                            ? 'They still owe ₦'.number_format($balance, 2).'. Record their payment or write it off first.'
                            : 'Their account is in credit by ₦'.number_format(abs($balance), 2).'. Settle it first.')
                        ->send();

                    $action->cancel();
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCustomers::route('/'),
            'view'  => Pages\ViewCustomer::route('/{record}'),
        ];
    }
}

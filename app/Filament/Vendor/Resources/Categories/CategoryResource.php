<?php

namespace App\Filament\Vendor\Resources\Categories;

use App\Models\Category;
use App\Services\Categories\ShopCategories;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A shop's own categories. Each shop has its own list: renaming or adding one
 * here never touches another shop, or where the website lists the products (that is
 * the market category, kept on each product separately).
 *
 * One level of sub-categories, as on the website: "Food" can hold "Rice", and "Rice"
 * cannot hold anything.
 */
class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static ?string $tenantOwnershipRelationshipName = 'vendor';

    protected static string|null|\BackedEnum $navigationIcon = 'heroicon-o-tag';

    protected static string|null|\UnitEnum $navigationGroup = 'Products';

    protected static ?string $navigationLabel = 'Categories';

    protected static ?int $navigationSort = 2;

    private static function allowed(string $permission): bool
    {
        $vendor = filament()->getTenant();

        return $vendor !== null && (auth()->user()?->hasVendorPermission($vendor->id, $permission) ?? false);
    }

    public static function canAccess(): bool
    {
        return self::allowed('view_products');
    }

    // Filament asks these rather than the policy, which is written for the
    // admin panel's Shield permissions.
    private static function answer(bool $allowed): Response
    {
        return $allowed ? Response::allow() : Response::deny();
    }

    private static function ownRecord(Model $record): bool
    {
        return (int) $record->vendor_id === (int) filament()->getTenant()?->id;
    }

    public static function getViewAnyAuthorizationResponse(): Response
    {
        return self::answer(self::allowed('view_products'));
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return self::answer(self::allowed('view_products') && self::ownRecord($record));
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return self::answer(self::allowed('edit_products'));
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return self::answer(self::allowed('edit_products') && self::ownRecord($record));
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return self::getEditAuthorizationResponse($record);
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    // Said outright rather than left to the panel's tenant scope, so the list
    // can never show another shop's categories or the market list.
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->forShop((int) filament()->getTenant()?->id);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->schema([
            TextInput::make('name')
                ->required()
                ->maxLength(80)
                // One "Snacks" per shop, whatever the case. Other shops may
                // have their own.
                ->rule(fn (?Category $record) => function (string $attribute, $value, \Closure $fail) use ($record) {
                    $taken = Category::forShop((int) filament()->getTenant()->id)
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $value))])
                        ->when($record, fn (Builder $q) => $q->whereKeyNot($record->id))
                        ->exists();

                    if ($taken) {
                        $fail('This shop already has a category with that name.');
                    }
                }),
            Select::make('parent_id')
                ->label('Inside')
                ->placeholder('Top level')
                ->options(fn (?Category $record) => Category::forShop(filament()->getTenant()->id)
                    ->topLevel()
                    ->when($record, fn (Builder $q) => $q->whereKeyNot($record->id))
                    ->orderBy('name')
                    ->pluck('name', 'id'))
                ->disabled(fn (?Category $record) => $record && $record->children()->exists())
                ->helperText(fn (?Category $record) => $record && $record->children()->exists()
                    ? 'This category has sub-categories, so it stays top-level.'
                    : 'Leave as Top level for a main category, or choose one to put this inside it.'),
            Select::make('market_category_id')
                ->label('Shoppers find it under')
                ->placeholder('Chosen from the name')
                ->options(fn () => Category::market()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                ->searchable()
                // Once chosen it can be changed, not emptied: its products must
                // stay somewhere on the website.
                ->required(fn (?Category $record) => $record?->market_category_id !== null)
                ->helperText('The category on the GadgetPlug website. Your own name stays in your shop, till and reports.'),
            TextInput::make('sort')
                ->label('Order')
                ->numeric()->integer()->minValue(0)->default(0)
                ->helperText('Lower comes first in lists.'),
            Toggle::make('is_active')->label('Active')->default(true)->inline(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('parent:id,name')->withCount('products'))
            // Parents first, each followed by its sub-categories.
            ->defaultSort(fn (Builder $query) => $query
                ->orderByRaw('COALESCE(parent_id, id)')
                ->orderByRaw('parent_id IS NOT NULL')
                ->orderBy('sort')
                ->orderBy('name'))
            ->columns([
                TextColumn::make('name')
                    ->formatStateUsing(fn ($state, Category $record) => $record->parent_id ? '— '.$state : $state)
                    ->weight(fn (Category $record) => $record->parent_id ? null : 'bold')
                    ->searchable(),
                TextColumn::make('parent.name')->label('Inside')->placeholder('Top level'),
                TextColumn::make('products_count')->label('Products')->alignEnd(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                self::deleteAction(),
            ])
            ->emptyStateHeading('No categories yet')
            ->emptyStateDescription('Add one here, or straight from the product form.')
            ->paginated([25, 50, 100]);
    }

    /**
     * Delete, moving its products somewhere first. A category with
     * sub-categories cannot go until they have been moved or deleted.
     */
    private static function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (Category $record) => self::canDelete($record))
            ->modalHeading(fn (Category $record) => 'Delete "'.$record->name.'"?')
            ->modalSubmitActionLabel('Delete')
            ->schema(fn (Category $record) => match (true) {
                $record->children()->exists() => [
                    Placeholder::make('blocked')->hiddenLabel()
                        ->content('It has sub-categories. Move or delete those first.'),
                ],
                $record->products()->exists() => [
                    Select::make('move_to')
                        ->label('Move its '.$record->products()->count().' products to')
                        ->options(fn () => collect(app(ShopCategories::class)->options((int) $record->vendor_id))->except($record->id)->all())
                        ->required(),
                ],
                default => [],
            })
            ->action(function (Category $record, array $data, Action $action) {
                if ($record->children()->exists()) {
                    Notification::make()->title('Move or delete its sub-categories first.')->warning()->send();
                    $action->halt();
                }

                DB::transaction(function () use ($record, $data) {
                    $target = isset($data['move_to'])
                        ? Category::forShop($record->vendor_id)->findOrFail($data['move_to'])
                        : null;

                    if ($target !== null) {
                        $record->products()->update(array_filter([
                            'category_id' => $target->id,
                            // Its website category follows when the new one has a match.
                            'market_category_id' => $target->market_category_id,
                            'updated_at' => now(),
                        ], fn ($v) => $v !== null));
                    }

                    $record->delete();
                });

                Notification::make()->title('Category deleted')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCategories::route('/'),
        ];
    }
}

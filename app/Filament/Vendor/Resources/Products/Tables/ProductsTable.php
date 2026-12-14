<?php

namespace App\Filament\Vendor\Resources\Products\Tables;

use App\Filament\Support\QuantityInput;
use App\Filament\Vendor\Resources\Products\Schemas\ProductForm;
use App\Models\AuditSession;
use App\Models\Product;
use App\Support\Quantity;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\BulkAction;
use App\Services\Products\ProductRemoval;
use Illuminate\Database\Eloquent\Collection;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ProductsTable
{
    // Neutral gray box + photo glyph — used wherever a product has no image.
    private const PLACEHOLDER_IMAGE = 'data:image/svg+xml,'.'<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><rect width="100" height="100" fill="%23e5e7eb"/><path d="M28 68l16-22 11 13 9-11 18 24" stroke="%239ca3af" stroke-width="5" fill="none" stroke-linecap="round" stroke-linejoin="round"/><circle cx="37" cy="36" r="7" fill="%239ca3af"/></svg>';

    private const REMOVAL_NOTE = 'A product that has never been used is deleted. One with sales, purchases, counts or stock is archived instead, kept for your records, and can be restored.';

    public static function configure(Table $table): Table
    {
        // Resolved once, directly, rather than via closures — contentGrid()'s
        // closure evaluation does not reliably receive $livewire the way
        // per-column hidden()/visible() closures do.
        $isGrid = $table->getLivewire()->displayMode === 'grid';
        $canSeeCostPrice = ProductForm::canSeeCostPrice();

        return $table
            ->contentGrid($isGrid
                ? ['default' => 1, 'sm' => 2, 'lg' => 3, 'xl' => 4]
                : null
            )
            ->columns([
                ViewColumn::make('card')
                    ->view('filament.vendor.products.grid-card')
                    ->viewData(['canSeeCostPrice' => $canSeeCostPrice])
                    ->visible($isGrid),

                Split::make([
                    ImageColumn::make('thumb')
                        ->label('')
                        ->getStateUsing(fn (Product $record): ?string => $record->catalogueImageUrl('thumb') ?: null
                        )
                        ->defaultImageUrl(self::PLACEHOLDER_IMAGE)
                        ->size(44)
                        ->grow(false),

                    Stack::make([
                        TextColumn::make('name')
                            ->weight(FontWeight::SemiBold)
                            ->searchable()
                            ->sortable()
                            ->wrap(),

                        TextColumn::make('eyebrow')
                            ->label('')
                            ->getStateUsing(fn (Product $record): ?string => trim(collect([$record->category?->name, $record->brand])->filter()->implode(' · ')) ?: null
                            )
                            ->color('gray')
                            ->size(TextSize::ExtraSmall),
                    ])->space(1),
                ])->hidden($isGrid),

                TextColumn::make('category.name')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->hidden($isGrid),

                TextColumn::make('price')
                    ->label('Price')
                    ->money('NGN')
                    ->weight(FontWeight::Bold)
                    ->description(fn (Product $record): ?string => ($canSeeCostPrice && $record->cost_price !== null)
                        ? 'Cost ₦'.number_format((float) $record->cost_price, 2)
                        : null, position: 'above')
                    ->sortable()
                    ->hidden($isGrid),

                // These three read the active store's product_store_stock row,
                // selected into store_quantity / store_reserved by
                // ProductResource::getEloquentQuery(). They deliberately do NOT
                // read products.stock_quantity: that column is the vendor-wide
                // mirror, and showing it here would report every store's stock
                // as the sum of all of them.
                TextColumn::make('store_quantity')
                    ->label('On Shelf')
                    ->numeric()
                    ->sortable()
                    ->state(fn (Product $record): int|float => Quantity::of($record->store_quantity ?? 0))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->hidden($isGrid),

                TextColumn::make('store_reserved')
                    ->label('Reserved')
                    ->numeric()
                    ->sortable()
                    ->state(fn (Product $record): int|float => Quantity::of($record->store_reserved ?? 0))
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->hidden($isGrid),

                TextColumn::make('store_available')
                    ->label('Available')
                    ->numeric()
                    ->state(fn (Product $record): int => max(
                        0,
                        Quantity::sub($record->store_quantity ?? 0, $record->store_reserved ?? 0),
                    ))
                    ->sortable(query: fn ($query, $direction) => $query->orderByRaw("COALESCE(store_quantity, 0) - COALESCE(store_reserved, 0) {$direction}")
                    )
                    ->badge()
                    ->color(fn (int $state): string => match (true) {
                        $state === 0 => 'danger',
                        $state < 5 => 'warning',
                        default => 'success',
                    })
                    ->hidden($isGrid),

                TextColumn::make('brand')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->hidden($isGrid),

                TextColumn::make('status')
                    ->badge()
                    ->getStateUsing(function (Product $record): string {
                        if ($record->status === 'published' && $record->unpublish_at?->isPast()) {
                            return 'expired';
                        }

                        return $record->status;
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'published' => 'success',
                        'draft' => 'gray',
                        'archived' => 'warning',
                        'expired' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->hidden($isGrid),

                TextColumn::make('published_at')
                    ->label('Goes Live')
                    ->since()
                    ->sortable()
                    ->placeholder('Immediately')
                    ->toggleable()
                    ->hidden($isGrid),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'draft' => 'Draft',
                        'published' => 'Published',
                        'archived' => 'Archived',
                    ]),
            ])
            ->recordActions([
                EditAction::make()
                    ->iconButton()
                    ->tooltip('Edit'),

                // Through ProductRemoval: a product with history is archived, not deleted.
                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->iconButton()
                    ->tooltip('Delete')
                    ->requiresConfirmation()
                    ->modalDescription(self::REMOVAL_NOTE)
                    ->visible(fn (Product $record): bool => \App\Filament\Vendor\Resources\Products\ProductResource::canDelete($record))
                    ->action(fn (Product $record) => app(ProductRemoval::class)->remove(collect([$record]), false, auth()->id())),

                Action::make('start_audit')
                    ->label('Start Inventory Count')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->iconButton()
                    ->tooltip('Start Inventory Count')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Initiate Inventory Audit')
                    ->modalDescription('Enter your physical count. A second storekeeper will verify this.')
                    ->slideOver()
                    ->form([
                        QuantityInput::apply(TextInput::make('count_a'), allowZero: true)
                            ->label('My Physical Count')
                            ->required(),
                    ])
                    ->visible(fn (?Product $record): bool =>
                        $record !== null &&
                        // Part of the old Inventory Count, switched per shop.
                        (bool) filament()->getTenant()?->hasInventoryCount() &&
                        !AuditSession::where('product_id', $record->id)->where('status', 'pending')->exists()
                    )
                    ->action(function (Product $record, array $data): void {
                        AuditSession::create([
                            'vendor_id' => $record->vendor_id,
                            'product_id' => $record->id,
                            'storekeeper_a_id' => auth()->id(),
                            'count_a' => Quantity::of($data['count_a']),
                            'status' => 'pending',
                        ]);
                    })
                    ->successNotificationTitle('Audit started — waiting for Storekeeper B to verify.'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('delete')
                        ->label('Delete selected')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription(self::REMOVAL_NOTE)
                        ->action(fn (Collection $records) => app(ProductRemoval::class)->remove(
                            $records->filter(fn (Product $p) => \App\Filament\Vendor\Resources\Products\ProductResource::canDelete($p))->values(),
                            false,
                            auth()->id(),
                        )),
                ]),
            ]);
    }
}

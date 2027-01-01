<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\PosSyncRejection;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The refused-offline-sales list, shared by the vendor panel (one business,
 * its own branches) and the admin panel (every business). Read-only in both:
 * the row is evidence of a sale the server did not take, not something to edit.
 */
final class SyncRejectionTable
{
    public static function configure(Table $table, bool $acrossVendors): Table
    {
        $tz = (string) config('reporting.timezone', 'Africa/Lagos');

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['vendor:id,name', 'store:id,name', 'user:id,name']))
            ->defaultSort('last_seen_at', 'desc')
            ->columns(array_values(array_filter([
                TextColumn::make('sale_completed_at')
                    ->label('Sale rung')
                    ->dateTime('d M Y, H:i')
                    ->timezone($tz)
                    ->placeholder('Unknown')
                    ->sortable(),
                $acrossVendors ? TextColumn::make('vendor.name')->label('Business')->searchable() : null,
                TextColumn::make('store.name')->label('Branch')->placeholder('Not stated'),
                TextColumn::make('user.name')->label('Till user')->placeholder('—'),
                TextColumn::make('total')->label('Total')->money('NGN')->placeholder('—'),
                TextColumn::make('status')
                    ->label('Server said')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === PosSyncRejection::STATUS_ERROR ? 'Error' : 'Refused')
                    ->color(fn (string $state): string => $state === PosSyncRejection::STATUS_ERROR ? 'danger' : 'warning'),
                TextColumn::make('reason')
                    ->label('Why, and what to do')
                    ->wrap()
                    ->limit(140)
                    ->description(fn (PosSyncRejection $record): ?string => $record->isOutstanding() ? $record->advice() : null),
                TextColumn::make('attempts')->label('Tries')->numeric(),
                TextColumn::make('last_seen_at')
                    ->label('Last tried')
                    ->since()
                    ->timezone($tz)
                    ->sortable(),
                TextColumn::make('synced_at')
                    ->label('Now')
                    ->badge()
                    ->state(fn (PosSyncRejection $record): string => $record->isOutstanding() ? 'Still missing' : 'Got in later')
                    ->color(fn (PosSyncRejection $record): string => $record->isOutstanding() ? 'danger' : 'success'),
            ])))
            ->filters(array_values(array_filter([
                TernaryFilter::make('outstanding')
                    ->label('Status')
                    ->placeholder('All')
                    ->trueLabel('Still missing')
                    ->falseLabel('Got in later')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query) => $query->whereNull('synced_at'),
                        false: fn (Builder $query) => $query->whereNotNull('synced_at'),
                    ),
                $acrossVendors
                    ? SelectFilter::make('vendor_id')->label('Business')->relationship('vendor', 'name')->searchable()
                    : SelectFilter::make('store_id')->label('Branch')->relationship('store', 'name'),
            ])))
            ->recordActions([
                Action::make('details')
                    ->label('What the till sent')
                    ->icon('heroicon-o-eye')
                    ->modalHeading('The sale as the till sent it')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (PosSyncRejection $record) => view('filament.shared.sync-rejection-detail', ['rejection' => $record])),
            ])
            ->emptyStateHeading('No refused offline sales')
            ->emptyStateDescription('Every sale the tills sent while offline has reached the server.');
    }
}

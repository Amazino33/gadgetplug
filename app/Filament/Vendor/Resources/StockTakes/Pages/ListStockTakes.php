<?php

namespace App\Filament\Vendor\Resources\StockTakes\Pages;

use App\Filament\Vendor\Resources\StockTakes\StockTakeResource;
use App\Models\Store;
use App\Services\ActiveStore;
use App\Services\StockTake\StockTakePlanner;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class ListStockTakes extends ListRecords
{
    protected static string $resource = StockTakeResource::class;

    protected ?string $subheading = 'Count this branch aisle by aisle over several days, while it keeps selling.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('open')
                ->label('New stock take')
                ->icon('heroicon-o-plus')
                ->modalHeading('New stock take')
                ->modalDescription('One stock take at a time per branch. It starts as a draft and becomes active when you assign the first task.')
                ->schema(StockTakeResource::openingFields())
                ->action(function (array $data) {
                    try {
                        $stockTake = app(StockTakePlanner::class)->open(
                            auth()->user(),
                            Store::findOrFail(ActiveStore::currentId()),
                            $data,
                        );
                    } catch (ValidationException|AuthorizationException $e) {
                        Notification::make()
                            ->title('Not done')
                            ->body($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $this->redirect(StockTakeResource::openUrl($stockTake));
                }),

            // Phase 5b: the owner's settings for deciding counts and for the
            // WhatsApp reminders. The owner's alone (not the platform admin,
            // who only watches counts).
            Action::make('count_settings')
                ->label('Count settings')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->visible(fn () => (bool) filament()->getTenant()?->isOwner(auth()->user()))
                ->modalHeading('Count settings')
                ->fillForm(fn () => [
                    'stock_take_owner_above' => filament()->getTenant()->stock_take_owner_above,
                    'stock_take_whatsapp_daily_limit' => filament()->getTenant()->stock_take_whatsapp_daily_limit ?? 20,
                ])
                ->schema([
                    \Filament\Forms\Components\TextInput::make('stock_take_owner_above')
                        ->label('Differences above this need the owner (₦)')
                        ->helperText('Leave empty to let managers decide any difference. With an amount, a count whose difference is worth more (at cost) waits for you.')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₦'),
                    \Filament\Forms\Components\TextInput::make('stock_take_whatsapp_daily_limit')
                        ->label('Most Stock Take WhatsApp messages a day')
                        ->helperText('Reminders, overdue and waiting-results messages, lock-out alerts: all of them together, for the whole shop. 0 sends none.')
                        ->integer()
                        ->required()
                        ->minValue(0)
                        ->maxValue(500),
                ])
                ->action(function (array $data) {
                    filament()->getTenant()->update([
                        'stock_take_owner_above' => filled($data['stock_take_owner_above'] ?? null) ? round((float) $data['stock_take_owner_above'], 2) : null,
                        'stock_take_whatsapp_daily_limit' => (int) $data['stock_take_whatsapp_daily_limit'],
                    ]);

                    Notification::make()->title('Count settings saved')->success()->send();
                }),

            // The shop's switch: stock takes open in the app (default) or on
            // the classic page. Instant, so the classic page can be brought
            // back at once if the app misbehaves.
            Action::make('opens_in')
                ->label(fn () => StockTakeResource::opensInApp() ? 'Opens in: the app' : 'Opens in: classic page')
                ->icon(fn () => StockTakeResource::opensInApp() ? 'heroicon-o-device-phone-mobile' : 'heroicon-o-rectangle-stack')
                ->color('gray')
                ->visible(fn () => auth()->user()?->isSuperAdmin() || filament()->getTenant()?->isOwner(auth()->user()))
                ->requiresConfirmation()
                ->modalHeading(fn () => StockTakeResource::opensInApp() ? 'Open stock takes on the classic page?' : 'Open stock takes in the app?')
                ->modalDescription(fn () => StockTakeResource::opensInApp()
                    ? 'For everyone in this shop, opening a stock take goes to the classic page. The app stays one click away. You can switch back at any time.'
                    : 'For everyone in this shop, opening a stock take goes to the Stock Take app: results, approval, tasks and the rest on one quick screen. The classic page stays one click away.')
                ->modalSubmitActionLabel(fn () => StockTakeResource::opensInApp() ? 'Use the classic page' : 'Use the app')
                ->action(function () {
                    $vendor = filament()->getTenant();
                    $vendor->update(['stock_take_opens_app' => ! StockTakeResource::opensInApp()]);

                    Notification::make()
                        ->title($vendor->fresh()->stock_take_opens_app ? 'Stock takes now open in the app' : 'Stock takes now open on the classic page')
                        ->success()
                        ->send();
                }),
        ];
    }
}

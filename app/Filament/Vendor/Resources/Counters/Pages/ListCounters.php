<?php

namespace App\Filament\Vendor\Resources\Counters\Pages;

use App\Filament\Vendor\Resources\Counters\CounterResource;
use App\Services\ActiveStore;
use App\Services\QrCode;
use App\Models\Store;
use App\Models\User;
use App\Services\StockTake\StockTakeAccess;
use App\Services\StockTake\StockTakeCodes;
use App\Services\StockTake\StockTakeCounters;
use App\Services\StockTake\StockTakeStaff;
use Illuminate\Support\Collection;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\HtmlString;

class ListCounters extends ListRecords
{
    protected static string $resource = CounterResource::class;

    protected ?string $subheading = 'People who count stock but have no use for the site. Each signs in with the shop\'s QR code, their name and a 6-digit code.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label('Add counter')
                ->icon('heroicon-o-plus')
                ->schema([
                    TextInput::make('name')
                        ->label('Name')
                        ->required()
                        ->maxLength(80)
                        ->helperText('As they will see it in the list when they sign in. Two people with the same first name need a surname or initial.'),
                    TextInput::make('phone')
                        ->label('Phone (optional)')
                        ->tel()
                        ->maxLength(30),
                    Select::make('stores')
                        ->label('Branches they may count at')
                        ->multiple()
                        ->options(fn () => filament()->getTenant()->stores()->orderByDesc('is_default')->orderBy('name')->pluck('name', 'id'))
                        ->default(fn () => array_filter([ActiveStore::currentId()]))
                        ->required()
                        ->visible(fn () => filament()->getTenant()->stores()->count() > 1),
                ])
                ->modalSubmitActionLabel('Add and show code')
                ->action(function (array $data) {
                    CounterResource::run(function () use ($data) {
                        $vendor = filament()->getTenant();
                        $result = app(StockTakeCounters::class)->add(
                            auth()->user(),
                            $vendor,
                            $data['name'],
                            $data['phone'] ?? null,
                            $data['stores'] ?? array_filter([ActiveStore::currentId()]),
                        );

                        CounterResource::showCode($result['counter']->name, $result['code']);
                    });
                }),

            // Phase 5: a QR per branch. The shop-wide QR keeps working until
            // the owner retires it.
            Action::make('qr')
                ->label('Sign-in QR codes')
                ->icon('heroicon-o-qr-code')
                ->color('gray')
                ->modalHeading('Stock Take sign-in QR codes')
                ->modalContent(function () {
                    $vendor = filament()->getTenant();
                    $counters = app(StockTakeCounters::class);

                    return view('filament.vendor.stock-take-branch-qrs', [
                        'branches' => $this->manageableBranches()->map(fn (Store $store) => [
                            'name' => $store->name,
                            'print' => route('stock-take.store-qr', ['vendor' => $vendor->slug, 'store' => $store->id]),
                        ]),
                        'shopUrl' => $counters->joinUrl($vendor),
                    ]);
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),

            Action::make('newBranchQr')
                ->label('New QR for a branch')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->schema([
                    Select::make('store')
                        ->label('Branch')
                        ->options(fn () => $this->manageableBranches()->pluck('name', 'id')->all())
                        ->required(),
                ])
                ->modalDescription('That branch\'s printed QR stops working at once; the other branches are not affected. Counters already signed in stay signed in.')
                ->action(function (array $data) {
                    CounterResource::run(function () use ($data) {
                        $store = $this->manageableBranches()->firstWhere('id', (int) $data['store']);

                        if ($store) {
                            app(StockTakeCounters::class)->rotateStoreJoinKey(auth()->user(), $store);
                            \Filament\Notifications\Notification::make()->title('New QR made for '.$store->name)->body('Open "Sign-in QR codes" to print it.')->success()->send();
                        }
                    });
                }),

            Action::make('retireShopQr')
                ->label('Retire the shop-wide QR')
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->visible(fn () => filament()->getTenant()?->stock_take_shop_qr_retired_at === null)
                ->requiresConfirmation()
                ->modalHeading('Retire the shop-wide QR?')
                ->modalDescription('The old QR that opens every branch stops working for good. From then on everyone signs in on their own branch\'s QR. Print the branch QRs first.')
                ->modalSubmitActionLabel('Retire it')
                ->action(function () {
                    CounterResource::run(function () {
                        app(StockTakeCounters::class)->retireShopQr(auth()->user(), filament()->getTenant());
                        \Filament\Notifications\Notification::make()->title('Shop-wide QR retired')->success()->send();
                    });
                }),

            // Staff who count (perform_stock_takes) can sign in on their
            // branch's QR with a code too, and keep their panel.
            Action::make('staffCode')
                ->label('Counting code for staff')
                ->icon('heroicon-o-key')
                ->color('gray')
                ->schema([
                    Select::make('user')
                        ->label('Staff member')
                        ->options(fn () => $this->staffWhoCount()->pluck('name', 'id')->all())
                        ->searchable()
                        ->required(),
                ])
                ->modalDescription('Makes a new 6-digit code, shown once. Any code they had stops working. They pick their name on their branch\'s QR and type it; that opens Stock Take only.')
                ->modalSubmitActionLabel('Make code')
                ->action(function (array $data) {
                    CounterResource::run(function () use ($data) {
                        $staff = $this->staffWhoCount()->firstWhere('id', (int) $data['user']);

                        if ($staff) {
                            $code = app(StockTakeCodes::class)->give(auth()->user(), filament()->getTenant(), $staff);
                            CounterResource::showCode($staff->name, $code);
                        }
                    });
                }),
        ];
    }

    /** @return Collection<int, Store> branches where this person manages counters */
    private function manageableBranches(): Collection
    {
        $vendor = filament()->getTenant();
        $user = auth()->user();

        return ActiveStore::accessibleFor($vendor, $user)
            ->filter(fn (Store $store) => StockTakeAccess::canManageCounters($user, (int) $vendor->id, (int) $store->id))
            ->values();
    }

    /** @return Collection<int, User> staff who count at a branch this person manages */
    private function staffWhoCount(): Collection
    {
        return $this->manageableBranches()
            ->flatMap(fn (Store $store) => StockTakeStaff::countersAt($store))
            ->reject(fn (User $user) => $user->isCounter())
            ->unique('id')
            ->sortBy('name')
            ->values();
    }
}

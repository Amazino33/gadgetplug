<?php

namespace App\Filament\Vendor\Resources\Customers\Pages;

use App\Filament\Vendor\Pages\ImportCustomers;
use App\Filament\Vendor\Resources\Customers\CustomerResource;
use App\Services\Customers\CustomerStats;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ManageCustomers extends ManageRecords
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // The shop is set here, never taken from the form: a customer
            // always belongs to the shop whose panel added them.
            CreateAction::make()
                ->mutateDataUsing(fn (array $data) => ['vendor_id' => filament()->getTenant()->id] + $data),

            // The customer list is where someone looks for the import, so the
            // way in is here as well as in the menu.
            Action::make('import')
                ->label('Import customers')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->url(fn () => ImportCustomers::getUrl())
                ->visible(fn () => ImportCustomers::canAccess()),
        ];
    }

    public function getTabs(): array
    {
        $vendorId = (int) filament()->getTenant()->id;

        return [
            'all' => Tab::make('All'),

            'owing' => Tab::make('Owing')
                ->icon('heroicon-m-banknotes')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('amount_owed', '>', 0)),

            // The top 10% of this shop's buyers by what they have spent.
            'top' => Tab::make('Top spenders')
                ->icon('heroicon-m-star')
                ->modifyQueryUsing(function (Builder $query) use ($vendorId) {
                    $threshold = CustomerStats::topSpenderThreshold($vendorId);

                    return $threshold === null
                        ? $query->whereRaw('1 = 0')
                        // Cast, not a plain binding: SQLite treats a bound
                        // float as text, and text never equals a number there.
                        : $query->whereRaw('total_spent >= CAST(? AS DECIMAL(14, 2))', [$threshold]);
                }),

            // Customers who used to come and have not for a month. Someone
            // who has never bought anything has not lapsed — they are under All.
            'inactive' => Tab::make('Inactive 30+ days')
                ->icon('heroicon-m-clock')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereNotNull('last_visit_at')
                    ->where('last_visit_at', '<', now()->subDays(30))),
        ];
    }
}

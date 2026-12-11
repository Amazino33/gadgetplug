<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Actions;

use App\Jobs\ExportPosSalesJob;
use App\Models\PosSale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ActiveStore;
use App\Services\Export\PosSales\PosSalesExporter;
use App\Services\Export\PosSales\PosSalesExportFilters;
use App\Support\Pos\BusinessDate;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The shop sales export, as a header action.
 *
 * One definition shared by Shop Sales and Reports, so the two buttons cannot
 * drift into offering different filters or different files. Gated on
 * export_sales, which the owner always holds by ownership.
 */
final class ExportPosSalesAction
{
    public static function make(string $name = 'exportSales'): Action
    {
        return Action::make($name)
            ->label('Export sales')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (): bool => self::allowed())
            ->modalHeading('Export shop sales')
            ->modalDescription('Every sale, payment line and item, laid out to match against the Moniepoint statements and the cash count.')
            ->modalSubmitActionLabel('Export')
            ->schema([
                Grid::make(2)->schema([
                    DatePicker::make('from')
                        ->label('From')
                        ->default(BusinessDate::today())
                        ->maxDate(BusinessDate::today())
                        ->required(),
                    DatePicker::make('to')
                        ->label('To')
                        ->default(BusinessDate::today())
                        ->maxDate(BusinessDate::today())
                        ->minDate(fn (Get $get) => $get('from'))
                        ->required(),
                ]),
                Grid::make(2)->schema([
                    Select::make('store_id')
                        ->label('Branch')
                        ->options(fn (): array => self::storeOptions())
                        ->placeholder('All branches')
                        ->visible(fn (): bool => count(self::storeOptions()) > 1),
                    Select::make('cashier_id')
                        ->label('Cashier')
                        ->options(fn (): array => self::cashierOptions())
                        ->searchable()
                        ->placeholder('All cashiers'),
                    Select::make('method')
                        ->label('Payment method')
                        ->options([
                            'cash'          => 'Cash',
                            'card'          => 'Card',
                            'bank_transfer' => 'Bank transfer',
                            'split'         => 'Split',
                            'debt'          => 'Credit (debt)',
                        ])
                        ->placeholder('All methods'),
                    Select::make('status')
                        ->label('Status')
                        ->options([
                            'completed'      => 'Completed',
                            'voided'         => 'Voided',
                            'refunded'       => 'Refunded',
                            'partial_refund' => 'Partly refunded',
                        ])
                        ->placeholder('All statuses'),
                ]),
                Select::make('format')
                    ->label('File type')
                    ->options([
                        PosSalesExportFilters::FORMAT_XLSX => 'Excel (.xlsx, one sheet each)',
                        PosSalesExportFilters::FORMAT_CSV  => 'CSV (one file per sheet, zipped)',
                    ])
                    ->default(PosSalesExportFilters::FORMAT_XLSX)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (array $data) {
                /** @var Vendor $vendor */
                $vendor   = filament()->getTenant();
                $user     = auth()->user();
                $exporter = app(PosSalesExporter::class);
                $filters  = self::filtersFor($vendor, $user, $data);

                if ($exporter->shouldQueue($vendor, $filters)) {
                    ExportPosSalesJob::dispatch($vendor->id, $user->id, $filters->toArray());

                    Notification::make()
                        ->title('Building your export')
                        ->body('That is a big range, so it is being built in the background. You will get a notification with a download link (valid for 24 hours) when it is ready.')
                        ->info()
                        ->send();

                    return null;
                }

                $fileName = $exporter->fileName($vendor, $filters);
                $path     = $exporter->export(
                    $vendor,
                    $filters,
                    $user,
                    storage_path('app/private/tmp/'.uniqid('pos-sales-', true).'.'.$filters->extension()),
                );

                return response()->download($path, $fileName)->deleteFileAfterSend();
            });
    }

    /**
     * The form's answers, made safe: branch limited to what this person may
     * see, and cost columns only for someone allowed to see costs.
     */
    public static function filtersFor(Vendor $vendor, User $user, array $data): PosSalesExportFilters
    {
        $unrestricted = $user->isSuperAdmin() || $vendor->isOwner($user);

        return PosSalesExportFilters::fromArray([
            ...$data,
            // Cost and profit lines: for those allowed to see both (Visibility).
            'include_costs'     => $unrestricted || (\App\Support\Visibility::cost($user, $vendor) && \App\Support\Visibility::profit($user, $vendor)),
            // Branches whose sales they may see (Visibility::reportStores).
            'allowed_store_ids' => $unrestricted || \App\Support\Visibility::otherBranches($user, $vendor)
                ? null
                : ActiveStore::accessibleFor($vendor, $user)->pluck('id')->all(),
        ]);
    }

    public static function allowed(): bool
    {
        $user   = auth()->user();
        $vendor = filament()->getTenant();

        return $vendor instanceof Vendor && $user && (
            $user->isSuperAdmin()
            || $vendor->isOwner($user)
            || $user->hasVendorPermission($vendor->id, 'export_sales')
        );
    }

    /** @return array<int, string> */
    private static function storeOptions(): array
    {
        $vendor = filament()->getTenant();
        $user   = auth()->user();

        return $vendor && $user ? \App\Support\Visibility::reportStores($vendor, $user)->pluck('name', 'id')->all() : [];
    }

    /** Everyone who has rung a sale for this vendor. */
    private static function cashierOptions(): array
    {
        $vendorId = filament()->getTenant()?->id;

        if (! $vendorId) {
            return [];
        }

        return User::query()
            ->whereIn('id', PosSale::query()->where('vendor_id', $vendorId)->select('cashier_id')->distinct())
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}

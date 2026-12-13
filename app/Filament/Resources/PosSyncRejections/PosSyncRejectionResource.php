<?php

declare(strict_types=1);

namespace App\Filament\Resources\PosSyncRejections;

use App\Filament\Resources\PosSyncRejections\Pages\ListPosSyncRejections;
use App\Filament\Support\SyncRejectionTable;
use App\Models\PosSyncRejection;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Every business's refused offline sales, for platform staff. Read-only.
 */
class PosSyncRejectionResource extends Resource
{
    protected static ?string $model = PosSyncRejection::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static string|null|UnitEnum $navigationGroup = 'Marketplace';

    protected static ?string $navigationLabel = 'Refused offline sales';

    protected static ?string $modelLabel = 'refused offline sale';

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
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

    public static function getNavigationBadge(): ?string
    {
        $missing = PosSyncRejection::query()->whereNull('synced_at')->count();

        return $missing > 0 ? (string) $missing : null;
    }

    public static function table(Table $table): Table
    {
        return SyncRejectionTable::configure($table, acrossVendors: true);
    }

    public static function getPages(): array
    {
        return ['index' => ListPosSyncRejections::route('/')];
    }
}

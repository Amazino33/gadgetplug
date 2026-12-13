<?php

declare(strict_types=1);

namespace App\Filament\Vendor\Resources\SyncRejections;

use App\Filament\Support\SyncRejectionTable;
use App\Filament\Vendor\Resources\SyncRejections\Pages\ListSyncRejections;
use App\Models\PosSyncRejection;
use App\Services\ActiveStore;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Offline sales the server refused, for the people who reconcile a branch.
 *
 * Gated by its own permission (view_sync_rejections): the till's copy of each
 * sale carries every line and payment. Scoped to the branches the user may work
 * in, in the query itself rather than only in the menu. A row the till sent
 * without a branch is shown only to the owner, who can see every branch.
 */
class SyncRejectionResource extends Resource
{
    protected static ?string $model = PosSyncRejection::class;

    protected static ?string $tenantOwnershipRelationshipName = 'vendor';

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static string|null|UnitEnum $navigationGroup = 'Sales Point';

    protected static ?string $navigationLabel = 'Refused offline sales';

    protected static ?string $modelLabel = 'refused offline sale';

    protected static ?int $navigationSort = 9;

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $vendor = filament()->getTenant();

        return $user !== null && $vendor !== null && (
            $user->isSuperAdmin()
            || $vendor->isOwner($user)
            || $user->hasVendorPermission($vendor->id, 'view_sync_rejections')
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
        $query = parent::getEloquentQuery();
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

    /** Still-missing sales at the branches this user can see. */
    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $missing = static::getEloquentQuery()->whereNull('synced_at')->count();

        return $missing > 0 ? (string) $missing : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return SyncRejectionTable::configure($table, acrossVendors: false);
    }

    public static function getPages(): array
    {
        return ['index' => ListSyncRejections::route('/')];
    }
}

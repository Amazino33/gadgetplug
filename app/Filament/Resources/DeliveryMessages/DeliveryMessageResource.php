<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryMessages;

use App\Filament\Resources\DeliveryMessages\Pages\ListDeliveryMessages;
use App\Filament\Resources\DeliveryMessages\Tables\DeliveryMessagesTable;
use App\Models\DeliveryMessage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Every WhatsApp and SMS message the platform has recorded: what is waiting
 * and when it will go, what failed and why, with Send now and Cancel.
 *
 * Super admin only, like the WhatsApp settings page beside it: the bodies hold
 * customers' phone numbers, addresses and delivery codes from every shop.
 */
class DeliveryMessageResource extends Resource
{
    protected static ?string $model = DeliveryMessage::class;

    protected static string|null|BackedEnum $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationLabel = 'WhatsApp messages';

    protected static ?string $modelLabel = 'WhatsApp message';

    protected static ?string $pluralModelLabel = 'WhatsApp messages';

    protected static ?string $slug = 'whatsapp-messages';

    // Straight after the WhatsApp settings page (90).
    protected static ?int $navigationSort = 91;

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canViewAny(): bool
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

    /** Messages not yet sent: queued (waiting their turn) or held (WhatsApp paused). */
    public static function getNavigationBadge(): ?string
    {
        $waiting = DeliveryMessage::query()->whereIn('status', ['queued', DeliveryMessage::STATUS_HELD])->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function table(Table $table): Table
    {
        return DeliveryMessagesTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListDeliveryMessages::route('/')];
    }
}

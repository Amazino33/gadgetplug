<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryMessages\Pages;

use App\Filament\Pages\MessagingSettings;
use App\Filament\Resources\DeliveryMessages\DeliveryMessageResource;
use App\Models\DeliveryMessage;
use App\Services\Messaging\WhatsAppGate;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListDeliveryMessages extends ListRecords
{
    protected static string $resource = DeliveryMessageResource::class;

    public function getSubheading(): ?string
    {
        $tz = (string) config('services.messaging.timezone', 'Africa/Lagos');
        $p3 = config('messaging.throttle.p3_window', ['08:00', '20:00']);

        $line = 'Times are Lagos time. Messages are spaced out on purpose, and reminders and daily summaries only go out '
            .$p3[0].'–'.$p3[1].'.';

        if (app(WhatsAppGate::class)->isPaused()) {
            $line = 'WhatsApp sending is PAUSED: nothing goes out until you press Resume on the WhatsApp page. '.$line;
        }

        return $line;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('settings')
                ->label('WhatsApp settings')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->url(MessagingSettings::getUrl()),
        ];
    }

    public function getTabs(): array
    {
        $count = fn (array $statuses): int => DeliveryMessage::query()->whereIn('status', $statuses)->count();

        return [
            'waiting' => Tab::make('Waiting')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['queued', DeliveryMessage::STATUS_HELD]))
                ->badge($count(['queued', DeliveryMessage::STATUS_HELD]) ?: null),
            'failed' => Tab::make('Failed')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'failed')),
            'sent' => Tab::make('Sent')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['sent', 'link_generated'])),
            'all' => Tab::make('All'),
        ];
    }
}

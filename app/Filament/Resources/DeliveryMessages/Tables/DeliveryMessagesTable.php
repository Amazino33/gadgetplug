<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryMessages\Tables;

use App\Models\DeliveryMessage;
use App\Services\Messaging\MessageQueueControl;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use RuntimeException;

final class DeliveryMessagesTable
{
    public static function configure(Table $table): Table
    {
        $tz = (string) config('services.messaging.timezone', 'Africa/Lagos');

        // One per request: it reads the jobs table once for the whole page.
        $control = app(MessageQueueControl::class);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['vendor:id,name', 'order:id,reference', 'sentBy:id,name']))
            ->defaultSort('id', 'desc')
            ->poll('60s')
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('d M, g:ia')
                    ->timezone($tz)
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state))
                    ->color(fn (string $state): string => match ($state) {
                        'sent', 'link_generated' => 'success',
                        'queued' => 'info',
                        DeliveryMessage::STATUS_HELD => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('scheduled')
                    ->label('Scheduled for')
                    ->state(fn (DeliveryMessage $record): ?string => self::schedule($record, $control, $tz)['text'])
                    ->color(fn (DeliveryMessage $record): ?string => self::schedule($record, $control, $tz)['color'])
                    ->description(fn (DeliveryMessage $record): ?string => self::schedule($record, $control, $tz)['note'])
                    ->placeholder('—'),

                TextColumn::make('template_key')
                    ->label('Message')
                    ->formatStateUsing(fn (?string $state): string => Str::headline((string) $state))
                    ->description(fn (DeliveryMessage $record): string => Str::limit(str_replace("\n", ' ', (string) $record->body), 70))
                    ->placeholder('Manual')
                    ->searchable(),

                TextColumn::make('to_number')
                    ->label('To')
                    ->description(fn (DeliveryMessage $record): string => Str::headline((string) $record->recipient_type)
                        .' · '.($record->channel === 'sms' ? 'SMS' : 'WhatsApp'))
                    ->searchable(),

                TextColumn::make('vendor.name')
                    ->label('Shop')
                    ->description(fn (DeliveryMessage $record): ?string => $record->order?->reference !== null ? 'Order #'.$record->order->reference : null)
                    ->placeholder('GadgetPlug'),

                TextColumn::make('priority')
                    ->label('Lane')
                    ->formatStateUsing(fn ($state): string => match ((int) $state) {
                        DeliveryMessage::P1 => 'Urgent',
                        DeliveryMessage::P3 => 'Reminder',
                        default => 'Normal',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('send_failures')->label('Tries')->numeric()->toggleable(),

                TextColumn::make('problem')
                    ->label('Problem')
                    ->state(fn (DeliveryMessage $record): ?string => $record->status === 'failed' ? self::problem($record) : null)
                    ->color('danger')
                    ->wrap()
                    ->limit(90)
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('channel')->options(['whatsapp' => 'WhatsApp', 'sms' => 'SMS']),
                SelectFilter::make('template_key')
                    ->label('Message type')
                    ->options(fn (): array => DeliveryMessage::query()
                        ->whereNotNull('template_key')->distinct()->orderBy('template_key')->pluck('template_key')
                        ->mapWithKeys(fn (string $key): array => [$key => Str::headline($key)])->all()),
                SelectFilter::make('priority')
                    ->label('Lane')
                    ->options([DeliveryMessage::P1 => 'Urgent', DeliveryMessage::P2 => 'Normal', DeliveryMessage::P3 => 'Reminder']),
                SelectFilter::make('vendor_id')->label('Shop')->relationship('vendor', 'name')->searchable(),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (DeliveryMessage $record): string => 'Message #'.$record->id)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->schema([
                        TextEntry::make('body')->label('Text')->state(fn (DeliveryMessage $record): string => (string) $record->body)
                            ->extraAttributes(['style' => 'white-space: pre-line']),
                        TextEntry::make('sent_at')->label('Sent')->dateTime('d M Y, g:ia')->timezone($tz)->placeholder('Not sent'),
                        TextEntry::make('sentBy.name')->label('Sent by hand by')->placeholder('—'),
                        TextEntry::make('provider_response')->label('What the provider said')
                            ->state(fn (DeliveryMessage $record): string => $record->provider_response
                                ? (string) json_encode($record->provider_response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                                : '—')
                            ->extraAttributes(['style' => 'white-space: pre-wrap; font-family: monospace; font-size: 12px']),
                    ]),

                Action::make('sendNow')
                    ->label('Send now')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->visible(fn (DeliveryMessage $record): bool => in_array($record->status, MessageQueueControl::SENDABLE, true))
                    ->requiresConfirmation()
                    ->modalHeading('Send this message now?')
                    ->modalDescription(fn (DeliveryMessage $record): string => 'It goes to '.$record->to_number.' straight away, skipping the usual spacing'
                        .((int) $record->priority === DeliveryMessage::P3 ? ' and the daytime hours for reminders' : '')
                        .'. Check it is still worth sending: an old reminder can confuse more than it helps.')
                    ->modalSubmitActionLabel('Send now')
                    ->action(function (DeliveryMessage $record) use ($control): void {
                        try {
                            $result = $control->sendNow($record, auth()->user());
                        } catch (RuntimeException $e) {
                            Notification::make()->title('Not sent')->body($e->getMessage())->warning()->send();

                            return;
                        }

                        match ($result->status) {
                            'sent' => Notification::make()->title('Sent')->success()->send(),
                            'link_generated' => Notification::make()->title('Link made: open it to send')->success()->send(),
                            default => Notification::make()->title('Sending failed')->body(self::problem($result))->danger()->send(),
                        };
                    }),

                Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (DeliveryMessage $record): bool => in_array($record->status, MessageQueueControl::CANCELLABLE, true))
                    ->requiresConfirmation()
                    ->modalHeading('Cancel this message?')
                    ->modalDescription('It will not be sent. The row stays here, marked Cancelled.')
                    ->modalSubmitActionLabel('Cancel message')
                    ->action(function (DeliveryMessage $record) use ($control): void {
                        try {
                            $control->cancel($record, auth()->user());
                            Notification::make()->title('Cancelled')->success()->send();
                        } catch (RuntimeException $e) {
                            Notification::make()->title('Not cancelled')->body($e->getMessage())->warning()->send();
                        }
                    }),
            ])
            ->toolbarActions([
                // No "send all now": a burst from one number is how WhatsApp
                // bans it. Waiting messages go out through the throttle.
                BulkAction::make('cancelSelected')
                    ->label('Cancel selected')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Only messages still waiting (queued or held) are cancelled. Anything already sent or failed is left as it is.')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records) use ($control): void {
                        $done = 0;
                        $skipped = 0;

                        foreach ($records as $record) {
                            try {
                                $control->cancel($record, auth()->user());
                                $done++;
                            } catch (RuntimeException) {
                                $skipped++;
                            }
                        }

                        Notification::make()
                            ->title($done.' '.Str::plural('message', $done).' cancelled')
                            ->body($skipped > 0 ? $skipped.' could not be (already sent, failed, or being sent right now).' : null)
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function statusLabel(string $state): string
    {
        return match ($state) {
            'link_generated' => 'Link made',
            DeliveryMessage::STATUS_HELD => 'Held (paused)',
            DeliveryMessage::STATUS_MERGED => 'Combined',
            default => ucfirst($state),
        };
    }

    /**
     * The "Scheduled for" cell. A queued message's next try is its job's
     * available_at; held waits for Resume; a queued row with no job is stuck.
     *
     * @return array{text: ?string, color: ?string, note: ?string}
     */
    public static function schedule(DeliveryMessage $record, MessageQueueControl $control, string $tz): array
    {
        if ($record->status === DeliveryMessage::STATUS_HELD) {
            return ['text' => 'When WhatsApp resumes', 'color' => 'warning', 'note' => null];
        }

        if ($record->status !== 'queued') {
            return ['text' => null, 'color' => null, 'note' => null];
        }

        if (! $control->canSeeQueue()) {
            return ['text' => 'Unknown', 'color' => 'gray', 'note' => 'The queue is not readable here'];
        }

        $job = $control->jobFor($record);

        if ($job === null) {
            return ['text' => 'Never: stuck', 'color' => 'danger', 'note' => 'No job will send it. Send now or cancel.'];
        }

        if ($job['reserved']) {
            return ['text' => 'Sending now', 'color' => 'success', 'note' => null];
        }

        $at = $job['available_at'];

        // A reminder outside its daytime hours is put back again when its job
        // runs: what matters is when the window opens (plus the throttle's
        // spread of up to ten minutes, so the morning backlog doesn't go at once).
        if ((int) $record->priority === DeliveryMessage::P3 && ($opens = self::nextP3Opening($tz)) !== null && $opens->gt($at)) {
            $at = $opens;
        }

        if ($at->isPast()) {
            return ['text' => 'Next minute', 'color' => 'info', 'note' => 'Due now'];
        }

        $local = $at->copy()->setTimezone($tz);
        $today = now()->setTimezone($tz);

        $text = match (true) {
            $local->isSameDay($today) => 'Today '.$local->format('g:ia'),
            $local->isSameDay($today->copy()->addDay()) => 'Tomorrow '.$local->format('g:ia'),
            default => $local->format('D j M, g:ia'),
        };

        return ['text' => $text, 'color' => null, 'note' => 'in '.$at->diffForHumans(now(), ['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2])];
    }

    /** When the reminders' daytime window next opens, or null while it is open. */
    public static function nextP3Opening(string $tz): ?\Carbon\CarbonInterface
    {
        [$from, $until] = config('messaging.throttle.p3_window', ['08:00', '20:00']);
        $local = now()->setTimezone($tz);

        $start = $local->copy()->setTimeFromTimeString($from);
        $end = $local->copy()->setTimeFromTimeString($until);

        if ($local->gte($start) && $local->lt($end)) {
            return null;
        }

        return ($local->lt($start) ? $start : $start->copy()->addDay())->utc();
    }

    /** Why a failed message failed, in one line. */
    public static function problem(DeliveryMessage $record): string
    {
        $response = (array) $record->provider_response;

        $text = $response['error'] ?? $response['message'] ?? $response['code'] ?? null;

        if (is_array($text)) {
            $text = json_encode($text);
        }

        return $text !== null ? Str::limit((string) $text, 200) : 'No reason recorded';
    }
}

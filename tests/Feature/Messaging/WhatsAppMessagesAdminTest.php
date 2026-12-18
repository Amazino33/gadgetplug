<?php

// The admin WhatsApp messages page: every recorded message, when a waiting one
// will next be tried (read from the real jobs table), Send now and Cancel.
// Neither may ever let the worker and the admin both send the same message.

use App\Filament\Resources\DeliveryMessages\DeliveryMessageResource;
use App\Filament\Resources\DeliveryMessages\Pages\ListDeliveryMessages;
use App\Filament\Resources\DeliveryMessages\Tables\DeliveryMessagesTable;
use App\Jobs\SendDeliveryMessageJob;
use App\Models\DeliveryMessage;
use App\Models\User;
use App\Services\Messaging\MessageQueueControl;
use App\Services\Messaging\MessagingService;
use App\Services\Messaging\WhatsAppGate;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'queue.default' => 'database',
        'services.messaging.whatsapp_driver' => 'wawp',
        'services.messaging.sms_driver' => 'log_null',
        'services.messaging.redirect_all_to' => null,
        'services.wawp.instance_id' => 'TEST_INSTANCE',
        'services.wawp.access_token' => 'TEST_TOKEN',
        'messaging.throttle.enabled' => true,
    ]);

    Http::fake(['api.wawp.net/*' => Http::response(['id' => 'true_123@c.us_ABC'], 200)]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function wamAdmin(): User
{
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    setPermissionsTeamId(null);
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    return $admin;
}

function wamMessage(array $over = []): DeliveryMessage
{
    return DeliveryMessage::create($over + [
        'vendor_id' => null,
        'recipient_type' => 'storekeeper',
        'channel' => 'whatsapp',
        'to_number' => '08031112222',
        'body' => 'You have 2 orders not yet dispatched.',
        'status' => 'queued',
        'template_key' => 'storekeeper_undispatched',
    ]);
}

/** A queued message with its job waiting in the database queue, as in production. */
function wamQueued(array $over = []): DeliveryMessage
{
    $message = wamMessage($over);
    app(MessagingService::class)->dispatch($message);

    return $message;
}

function wamJobFor(DeliveryMessage $message): ?object
{
    return DB::table('jobs')->get()->first(
        fn ($job) => MessageQueueControl::messageIdFromPayload($job->payload) === $message->id
    );
}

it('is for super admins only', function () {
    $url = DeliveryMessageResource::getUrl('index');

    $this->actingAs(User::factory()->create());
    expect(DeliveryMessageResource::canAccess())->toBeFalse();
    expect($this->get($url)->isOk())->toBeFalse();

    $this->actingAs(wamAdmin());
    expect(DeliveryMessageResource::canAccess())->toBeTrue();
    wamQueued();
    $this->get($url)->assertOk()->assertSee('Storekeeper Undispatched');
});

it('lists waiting messages on the Waiting tab and not the sent ones', function () {
    $this->actingAs(wamAdmin());

    $waiting = wamQueued();
    $sent = wamMessage(['status' => 'sent', 'sent_at' => now()]);

    Livewire::test(ListDeliveryMessages::class)
        ->assertCanSeeTableRecords([$waiting])
        ->assertCanNotSeeTableRecords([$sent]);
});

it('reads the message id out of a real queued job', function () {
    $message = wamQueued();

    $job = DB::table('jobs')->first();

    expect(MessageQueueControl::messageIdFromPayload($job->payload))->toBe($message->id)
        ->and(MessageQueueControl::messageIdFromPayload('{"displayName":"App\\\\Jobs\\\\Other"}'))->toBeNull();
});

it('shows when a waiting message will next be tried, and flags one no job will ever send', function () {
    $this->travelTo(now()->setTimezone('Africa/Lagos')->setTime(12, 0)->utc());

    $scheduled = wamQueued();
    $stuck = wamMessage();
    $held = wamMessage(['status' => DeliveryMessage::STATUS_HELD]);

    $control = app(MessageQueueControl::class);

    // dispatch() delays a non-urgent message by the digest window (2 minutes).
    expect(DeliveryMessagesTable::schedule($scheduled, $control, 'Africa/Lagos')['text'])->toBe('Today 12:02pm')
        ->and(DeliveryMessagesTable::schedule($stuck, $control, 'Africa/Lagos')['text'])->toBe('Never: stuck')
        ->and(DeliveryMessagesTable::schedule($held, $control, 'Africa/Lagos')['text'])->toBe('When WhatsApp resumes');
});

it('shows a reminder queued at night going out when its daytime hours open, not in a minute', function () {
    $this->travelTo(now()->setTimezone('Africa/Lagos')->setTime(23, 30)->utc());

    $reminder = wamQueued(['template_key' => 'storekeeper_undispatched']);
    $normal = wamQueued(['template_key' => 'storekeeper_new_order', 'to_number' => '08039998888']);

    $control = app(MessageQueueControl::class);

    expect((int) $reminder->priority)->toBe(DeliveryMessage::P3)
        ->and(DeliveryMessagesTable::schedule($reminder, $control, 'Africa/Lagos')['text'])->toBe('Tomorrow 8:00am')
        ->and(DeliveryMessagesTable::schedule($normal, $control, 'Africa/Lagos')['text'])->toBe('Today 11:32pm');
});

it('sends now: takes the job off the queue, sends once, records who and keeps the gap for the next one', function () {
    $admin = wamAdmin();
    $message = wamQueued();
    expect(wamJobFor($message))->not->toBeNull();

    $result = app(MessageQueueControl::class)->sendNow($message, $admin);

    expect($result->status)->toBe('sent')
        ->and($result->sent_by)->toBe($admin->id)
        ->and(wamJobFor($message))->toBeNull()
        ->and((float) Cache::get('whatsapp-gate:last-send'))->toBeGreaterThan(0);

    Http::assertSentCount(1);

    // The worker can't send it a second time even if it had a copy of the job.
    (new SendDeliveryMessageJob($message->id))->handle(app(MessagingService::class));
    Http::assertSentCount(1);
});

it('sends now from the table, a reminder outside its daytime hours included', function () {
    $this->travelTo(now()->setTimezone('Africa/Lagos')->setTime(23, 30)->utc());
    $this->actingAs(wamAdmin());

    $message = wamQueued(['template_key' => 'vendor_daily_summary', 'priority' => DeliveryMessage::P3]);

    Livewire::test(ListDeliveryMessages::class)
        ->callTableAction('sendNow', $message)
        ->assertNotified('Sent');

    expect($message->fresh()->status)->toBe('sent');
});

it('retries a failed message with Send now', function () {
    $message = wamMessage(['status' => 'failed', 'provider_response' => ['error' => 'invalid_session']]);

    expect(app(MessageQueueControl::class)->sendNow($message)->status)->toBe('sent');
});

it('will not send by hand while WhatsApp is paused', function () {
    $message = wamQueued();
    app(WhatsAppGate::class)->pause('test');

    expect(fn () => app(MessageQueueControl::class)->sendNow($message))
        ->toThrow(RuntimeException::class, 'paused');

    expect($message->fresh()->status)->toBe('queued')
        ->and(wamJobFor($message))->not->toBeNull();
    Http::assertNothingSent();
});

it('will not send or cancel a message a worker is sending right now', function () {
    $message = wamQueued();
    DB::table('jobs')->where('id', wamJobFor($message)->id)->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);

    expect(fn () => app(MessageQueueControl::class)->sendNow($message))->toThrow(RuntimeException::class, 'right now');
    expect(fn () => app(MessageQueueControl::class)->cancel($message))->toThrow(RuntimeException::class, 'right now');

    expect($message->fresh()->status)->toBe('queued');
    Http::assertNothingSent();
});

it('cancels: the job is removed, the row stays as Cancelled, and nothing is ever sent', function () {
    $admin = wamAdmin();
    $message = wamQueued();

    app(MessageQueueControl::class)->cancel($message, $admin);

    $fresh = $message->fresh();
    expect($fresh->status)->toBe(DeliveryMessage::STATUS_CANCELLED)
        ->and($fresh->provider_response['cancelled_by'])->toBe($admin->id)
        ->and(wamJobFor($message))->toBeNull();

    (new SendDeliveryMessageJob($message->id))->handle(app(MessagingService::class));
    Http::assertNothingSent();
});

it('cancels a held message, so Resume does not send it', function () {
    $message = wamMessage(['status' => DeliveryMessage::STATUS_HELD]);
    app(WhatsAppGate::class)->pause('test');

    app(MessageQueueControl::class)->cancel($message);
    expect(app(WhatsAppGate::class)->resume())->toBe(0);
});

it('bulk-cancels only what is still waiting', function () {
    $this->actingAs(wamAdmin());

    $a = wamQueued();
    $b = wamMessage(['status' => DeliveryMessage::STATUS_HELD]);
    $sent = wamMessage(['status' => 'sent', 'sent_at' => now()]);

    Livewire::test(ListDeliveryMessages::class, ['activeTab' => 'all'])
        ->callTableBulkAction('cancelSelected', [$a, $b, $sent]);

    expect($a->fresh()->status)->toBe(DeliveryMessage::STATUS_CANCELLED)
        ->and($b->fresh()->status)->toBe(DeliveryMessage::STATUS_CANCELLED)
        ->and($sent->fresh()->status)->toBe('sent');
});

it('does not offer Send now or Cancel on a sent message', function () {
    $this->actingAs(wamAdmin());
    $sent = wamMessage(['status' => 'sent', 'sent_at' => now()]);

    Livewire::test(ListDeliveryMessages::class, ['activeTab' => 'all'])
        ->assertTableActionHidden('sendNow', $sent)
        ->assertTableActionHidden('cancel', $sent);
});

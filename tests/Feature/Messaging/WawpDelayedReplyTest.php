<?php

use App\Jobs\SendDeliveryMessageJob;
use App\Models\DeliveryMessage;
use App\Models\PlatformMessagingSetting;
use App\Services\Messaging\MessagingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// Wawp answers "queued_with_protective_delay" when it accepts a message and
// sends it a few seconds later. That was read as a failure: the same message
// was sent again, up to three times, and counted towards pausing WhatsApp.

it('counts a message Wawp accepted for later as sent, and sends it once', function () {
    config([
        'services.messaging.whatsapp_driver' => 'wawp',
        'services.messaging.redirect_all_to' => null,
        'services.wawp.instance_id' => 'I',
        'services.wawp.access_token' => 'K',
    ]);
    Http::fake(['api.wawp.net/*' => Http::response(['code' => 'queued_with_protective_delay', 'status' => 'queued', 'job_id' => 'j1'])]);

    $message = DeliveryMessage::create([
        'vendor_id' => null, 'recipient_type' => 'customer', 'channel' => 'whatsapp', 'to_number' => '08030000001',
        'body' => 'Your order is confirmed', 'status' => 'queued', 'template_key' => 'customer_received',
    ]);

    foreach ([1, 2] as $try) {
        (new SendDeliveryMessageJob($message->id))->withFakeQueueInteractions()->handle(app(MessagingService::class));
    }

    expect($message->fresh()->status)->toBe('sent')
        ->and($message->fresh()->send_failures)->toBe(0)
        ->and(PlatformMessagingSetting::current()->whatsapp_consecutive_failures)->toBe(0);
    Http::assertSentCount(1);
});

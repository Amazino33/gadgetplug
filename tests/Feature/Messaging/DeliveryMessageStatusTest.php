<?php

use App\Models\DeliveryMessage;
use Illuminate\Support\Facades\DB;

/**
 * delivery_messages.status was an ENUM that never learned 'held' or 'merged',
 * so production's MySQL refused both and those messages were lost. SQLite does
 * not enforce the ENUM, so these guard the list the code checks instead.
 */

test('every STATUS_ constant on the model is one of the allowed statuses', function () {
    $constants = collect((new ReflectionClass(DeliveryMessage::class))->getConstants())
        ->filter(fn ($value, $name) => str_starts_with($name, 'STATUS_'));

    expect($constants)->not->toBeEmpty();

    foreach ($constants as $name => $value) {
        expect(in_array($value, DeliveryMessage::STATUSES, true))->toBeTrue("DeliveryMessage::{$name} ('{$value}') is missing from STATUSES");
    }
});

test('every status written in the messaging code is an allowed status', function () {
    $files = collect(['app/Jobs', 'app/Services/Messaging', 'app/Http', 'app/Filament', 'app/Console'])
        ->flatMap(fn ($dir) => File::allFiles(base_path($dir)))
        ->filter(fn ($file) => $file->getExtension() === 'php')
        ->filter(fn ($file) => str_contains($file->getContents(), 'DeliveryMessage'));

    $written = [];
    foreach ($files as $file) {
        // update(['status' => 'x']) / create([... 'status' => 'x' ...]) on a message.
        preg_match_all("/'status'\s*=>\s*'([a-z_]+)'/", $file->getContents(), $m);
        foreach ($m[1] as $status) {
            $written[$status][] = $file->getRelativePathname();
        }
    }

    // Files that also write other models' statuses (orders, payouts) are not
    // about messages; only flag values no model of ours would use for one.
    $notMessageStatuses = ['pending', 'paid', 'processing', 'shipped', 'delivered', 'cancelled', 'refunded', 'completed', 'packed', 'approved', 'rejected', 'open', 'closed', 'draft', 'published', 'active', 'inactive'];

    foreach ($written as $status => $where) {
        if (in_array($status, $notMessageStatuses, true)) {
            continue;
        }

        expect(in_array($status, DeliveryMessage::STATUSES, true))->toBeTrue("'{$status}' is written in ".implode(', ', array_unique($where)).' but is not in DeliveryMessage::STATUSES');
    }
});

test('a message can be held and merged, and keeps the status', function () {
    $message = DeliveryMessage::withoutEvents(fn () => DeliveryMessage::forceCreate([
        'vendor_id' => null, 'order_id' => null, 'recipient_type' => 'customer', 'channel' => 'whatsapp',
        'to_number' => '2348000000000', 'body' => 'Your order is on its way', 'status' => 'queued', 'priority' => DeliveryMessage::P2,
    ]));

    foreach ([DeliveryMessage::STATUS_HELD, DeliveryMessage::STATUS_MERGED, 'queued'] as $status) {
        $message->update(['status' => $status]);
        expect(DB::table('delivery_messages')->where('id', $message->id)->value('status'))->toBe($status);
    }
});

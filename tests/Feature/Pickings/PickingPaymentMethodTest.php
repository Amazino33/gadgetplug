<?php

// Phase 1 of the monthly store statement: from now on every picker payment row
// says how it was paid and who took it, so a banked part-payment can be traced
// to the drawer it went into. Expected cash is deliberately unchanged here.

use App\Actions\Pickings\RecordPickingPaymentAction;
use App\Actions\Pickings\ReleaseToPickerAction;
use App\Models\PickingLedgerEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/Helpers.php';

uses(RefreshDatabase::class);

test('a banked part-payment and the payment that completes the unit each keep their own method and collector', function () {
    $vendor = pickingVendor();
    $store = $vendor->defaultStore;
    $picker = pickingPicker($vendor);
    $product = pickingProduct($vendor, $store, 5, price: 10000);

    $picking = app(ReleaseToPickerAction::class)->execute(
        $picker, $store, [['product_id' => $product->id, 'quantity' => 1]],
    );
    $line = $picking->items->first();

    $first = User::factory()->create();
    $second = User::factory()->create();

    // N5,000 cash that completes nothing, then N5,000 by transfer that does.
    app(RecordPickingPaymentAction::class)->execute($picker, $store, 5000, [$line->id], userId: $first->id, paymentMethod: 'cash');
    app(RecordPickingPaymentAction::class)->execute($picker, $store, 5000, [$line->id], userId: $second->id, paymentMethod: 'bank_transfer');

    $rows = PickingLedgerEntry::where('picking_item_id', $line->id)
        ->where('direction', PickingLedgerEntry::DIRECTION_PAYMENT)
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->payment_method)->toBe('cash')
        ->and((int) $rows[0]->collected_by)->toBe($first->id)
        ->and((float) $rows[0]->quantity)->toBe(0.0)
        ->and($rows[1]->payment_method)->toBe('bank_transfer')
        ->and((int) $rows[1]->collected_by)->toBe($second->id);
});

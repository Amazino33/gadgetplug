<?php

use App\Models\PosCustomer;
use App\Models\PosSale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function customerAtTillContext(): array
{
    (new VendorPermissionsSeeder)->run();
    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Customer Till Store']);
    VendorRoles::seedFor($vendor);
    setPermissionsTeamId($vendor->id);
    $rival = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Rival Store']);

    return [
        'owner' => $owner,
        'vendor' => $vendor,
        'ada' => PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Ada', 'phone' => '08031234567', 'email' => 'first@example.test']),
        'theirs' => PosCustomer::create(['vendor_id' => $rival->id, 'name' => 'Not Yours', 'phone' => '08031234999', 'email' => 'second@example.test']),
    ];
}

it('names the customer on a sale opened from Sales history, so its reprint does too', function () {
    $ctx = customerAtTillContext();
    foreach ([$ctx['ada']->id, null] as $i => $customerId) {
        PosSale::create([
            'reference' => 'POS-C'.$i, 'vendor_id' => $ctx['vendor']->id, 'cashier_id' => $ctx['owner']->id,
            'customer_id' => $customerId, 'subtotal' => 1000, 'discount_amount' => 0, 'vat_amount' => 0, 'total' => 1000,
            'amount_tendered' => 1000, 'change_given' => 0, 'payment_method' => 'cash', 'status' => 'completed',
            'completed_at' => now()->subMinutes($i),
        ]);
    }
    Sanctum::actingAs($ctx['owner']);

    $this->getJson('/api/pos/sales/history?vendor_id='.$ctx['vendor']->id)->assertOk()
        ->assertJsonPath('data.0.customer.name', 'Ada')
        ->assertJsonPath('data.0.customer.phone', '08031234567')
        ->assertJsonPath('data.1.customer', null);
});

it('searches customers by name, phone or email in this shop only', function (string $q, array $found) {
    $ctx = customerAtTillContext();
    Sanctum::actingAs($ctx['owner']);

    $names = $this->getJson('/api/pos/customers?vendor_id='.$ctx['vendor']->id.'&q='.$q)->assertOk()->json('*.name');

    expect($names)->toBe($found);
})->with([['0803', ['Ada']], ['4999', []], ['ada', ['Ada']], ['Yours', []], ['example.test', ['Ada']]]);

it("gives a customer's balance to their own shop's till only", function () {
    $ctx = customerAtTillContext();
    $this->getJson("/api/pos/customers/{$ctx['ada']->id}/outstanding")->assertUnauthorized();
    Sanctum::actingAs($ctx['owner']);

    $this->getJson("/api/pos/customers/{$ctx['ada']->id}/outstanding")->assertOk()->assertJsonPath('outstanding', 0);
    $this->getJson("/api/pos/customers/{$ctx['theirs']->id}/outstanding")->assertNotFound();
});

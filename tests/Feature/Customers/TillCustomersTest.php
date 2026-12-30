<?php

use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Customers\CustomerStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// The till's own copy of the shop's customers, and customers added on it with
// no signal arriving with the sales they were added for.

function tillCustomerSale(array $ctx, array $sale = []): array
{
    return array_merge([
        'offline_id'      => 'till-'.uniqid('', true),
        'customer_id'     => null,
        'items'           => [[
            'product_id' => $ctx['product']->id, 'product_name' => 'Credit Widget',
            'unit_price' => 10000.0, 'quantity' => 1, 'total' => 10000.0,
        ]],
        'total'           => 10000.0,
        'vat_amount'      => 0,
        'payment_method'  => 'cash',
        'amount_tendered' => 10000.0,
        'completed_at'    => now()->toDateTimeString(),
        'payments'        => null,
    ], $sale);
}

function tillSignedIn(): array
{
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    return $ctx;
}

function otherShopCustomer(array $extra = []): PosCustomer
{
    $other = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Rival Store']);

    return PosCustomer::create(['vendor_id' => $other->id, 'name' => 'Not Yours', 'phone' => '08031234567', ...$extra]);
}

// ── The download ────────────────────────────────────────────────────────────

it('sends every customer of this shop, page by page, and nobody else\'s', function () {
    $ctx = tillSignedIn();
    otherShopCustomer();
    foreach (range(1, 6) as $i) {
        PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => "C{$i}", 'phone' => "0803000000{$i}"]);
    }
    PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Hidden', 'is_active' => false]);
    PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Deleted'])->delete();

    $seen = collect();
    $after = 0;
    do {
        $page = $this->getJson("/api/pos/customers/all?vendor_id={$ctx['vendor']->id}&after_id={$after}&limit=3")->assertOk()->json();
        $seen = $seen->merge($page['customers']);
        $after = $page['next'];
    } while ($after !== null);

    expect($seen)->toHaveCount(7)
        ->and($seen->pluck('name')->all())->toBe(['Ada Obi', 'C1', 'C2', 'C3', 'C4', 'C5', 'C6'])
        ->and($seen->pluck('vendor_id')->unique()->all())->toBe([$ctx['vendor']->id]);

    $this->getJson("/api/pos/customers/changes?vendor_id={$ctx['vendor']->id}")->assertOk()->assertJsonPath('total', 7);
});

it('will not send another shop\'s customers to a till signed in elsewhere', function () {
    tillSignedIn();
    $theirs = otherShopCustomer();

    $this->getJson("/api/pos/customers/all?vendor_id={$theirs->vendor_id}")->assertForbidden();
    $this->getJson("/api/pos/customers/changes?vendor_id={$theirs->vendor_id}&since=0")->assertForbidden();
    $this->patchJson("/api/pos/customers/{$theirs->id}", ['name' => 'Mine now', 'phone' => '08039999999'])->assertNotFound();

    expect($theirs->fresh()->name)->toBe('Not Yours');
});

it('carries the figures the back office shows', function () {
    $ctx = tillSignedIn();
    $ctx['customer']->update(['credit_limit' => 50000]);

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        tillCustomerSale($ctx, ['customer_id' => $ctx['customer']->id]),
        tillCustomerSale($ctx, ['customer_id' => $ctx['customer']->id, 'payment_method' => 'debt', 'amount_tendered' => 0]),
    ]])->assertOk()->assertJsonPath('results.1.status', 'synced');

    $sale = PosSale::where('payment_method', 'cash')->first();
    $this->postJson("/api/pos/sales/{$sale->id}/return", [
        'refund_method' => 'cash',
        'items' => [['product_id' => $ctx['product']->id, 'quantity' => 1]],
    ])->assertSuccessful();

    $row = $this->getJson("/api/pos/customers/all?vendor_id={$ctx['vendor']->id}")->assertOk()->json('customers.0');
    $stats = CustomerStats::find($ctx['vendor']->id, $ctx['customer']->id);

    expect((float) $row['amount_owed'])->toBe(10000.0)
        ->and((float) $row['credit_limit'])->toBe(50000.0)
        ->and($row['visits'])->toBe((int) $stats->visits)
        ->and((float) $row['total_spent'])->toBe((float) $stats->total_spent)
        ->and($row['last_visit_at'])->not->toBeNull();
});

it('then sends only what changed, and who to drop', function () {
    $ctx = tillSignedIn();
    $vendor = $ctx['vendor']->id;
    $quiet = PosCustomer::create(['vendor_id' => $vendor, 'name' => 'Quiet', 'phone' => '08030000001']);
    $gone = PosCustomer::create(['vendor_id' => $vendor, 'name' => 'Gone', 'phone' => '08030000002']);

    $this->travel(10)->minutes();
    $cursor = $this->getJson("/api/pos/customers/changes?vendor_id={$vendor}")->json('cursor');

    $this->getJson("/api/pos/customers/changes?vendor_id={$vendor}&since={$cursor}")
        ->assertJsonCount(0, 'changed')->assertJsonCount(0, 'removed');

    // A sale does not touch the customer's own row, yet their figures move.
    $this->postJson('/api/pos/sync', ['vendor_id' => $vendor, 'sales' => [
        tillCustomerSale($ctx, ['customer_id' => $ctx['customer']->id]),
    ]])->assertJsonPath('results.0.status', 'synced');
    $gone->delete();

    $answer = $this->getJson("/api/pos/customers/changes?vendor_id={$vendor}&since={$cursor}")->assertOk()->json();

    expect(collect($answer['changed'])->pluck('id')->all())->toBe([$ctx['customer']->id])
        ->and($answer['changed'][0]['visits'])->toBe(1)
        ->and($answer['removed'])->toBe([$gone->id])
        ->and($answer['total'])->toBe(2);

    $this->travel(8)->days();
    $this->getJson("/api/pos/customers/changes?vendor_id={$vendor}&since={$cursor}")->assertJsonPath('full', true);
    expect($quiet->exists)->toBeTrue();
});

// ── Added at the till ───────────────────────────────────────────────────────

it('adds a customer once however often the till sends them', function () {
    $ctx = tillSignedIn();
    $new = ['vendor_id' => $ctx['vendor']->id, 'client_ref' => 'ref-1', 'name' => 'Bola', 'phone' => '+234 805 000 0001'];

    $first = $this->postJson('/api/pos/customers', $new)->assertCreated()
        ->assertJsonPath('phone', '08050000001')->assertJsonPath('client_ref', 'ref-1')->assertJsonPath('visits', 0);
    $this->postJson('/api/pos/customers', $new)->assertOk()->assertJsonPath('id', $first->json('id'));

    // Another till, another format: the same person.
    $this->postJson('/api/pos/customers', ['client_ref' => 'ref-2', 'phone' => '2348050000001'] + $new)
        ->assertOk()->assertJsonPath('id', $first->json('id'));

    expect(PosCustomer::where('phone', '08050000001')->count())->toBe(1);
});

it('corrects a customer from the till, but not onto somebody else\'s number', function () {
    $ctx = tillSignedIn();
    $other = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Bola', 'phone' => '08050000001']);

    $this->patchJson("/api/pos/customers/{$other->id}", ['name' => 'Bola A', 'phone' => '+2348031234567'])
        ->assertStatus(422)->assertJsonPath('errors.phone.0', 'That number belongs to Ada Obi.');

    $this->patchJson("/api/pos/customers/{$other->id}", ['name' => 'Bola A', 'phone' => '+2348050000002', 'email' => 'b@example.com'])
        ->assertOk()->assertJsonPath('name', 'Bola A')->assertJsonPath('phone', '08050000002');
});

// ── Arriving with a sale ────────────────────────────────────────────────────

it('creates a customer added offline once, across two sales and a repeated sync', function () {
    $ctx = tillSignedIn();
    $who = ['client_ref' => 'ref-9', 'name' => 'Chidi', 'phone' => '0805 000 0009', 'email' => null];
    $batch = ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        tillCustomerSale($ctx, ['customer' => $who]),
        tillCustomerSale($ctx, ['customer' => $who, 'payment_method' => 'debt', 'amount_tendered' => 0]),
    ]];

    $this->postJson('/api/pos/sync', $batch)->assertOk()
        ->assertJsonPath('results.0.status', 'synced')->assertJsonPath('results.1.status', 'synced');
    $this->postJson('/api/pos/sync', $batch)->assertOk()->assertJsonPath('results.0.status', 'duplicate');
    // And the till's own upload of the person, afterwards.
    $this->postJson('/api/pos/customers', ['vendor_id' => $ctx['vendor']->id] + $who)->assertOk();

    $chidi = PosCustomer::where('client_ref', 'ref-9')->sole();

    expect($chidi->phone)->toBe('08050000009')
        ->and(PosCustomer::where('vendor_id', $ctx['vendor']->id)->count())->toBe(2)
        ->and(PosSale::where('customer_id', $chidi->id)->count())->toBe(2)
        ->and((float) PosCustomerLedgerEntry::where('pos_customer_id', $chidi->id)->sum('amount'))->toBe(10000.0);
});

it('links a customer added offline to the one who already has that number', function (string $typed) {
    $ctx = tillSignedIn();

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        tillCustomerSale($ctx, ['customer' => ['client_ref' => 'ref-x', 'name' => 'ada', 'phone' => $typed]]),
    ]])->assertJsonPath('results.0.status', 'synced');

    expect(PosSale::sole()->customer_id)->toBe($ctx['customer']->id)
        ->and(PosCustomer::count())->toBe(1)
        ->and($ctx['customer']->fresh()->name)->toBe('Ada Obi');
})->with(['08031234567', '+234 803 123 4567', '2348031234567']);

it('never matches a number or reference belonging to another shop', function () {
    $ctx = tillSignedIn();
    $theirs = otherShopCustomer(['phone' => '08059999999', 'client_ref' => 'ref-same']);

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        tillCustomerSale($ctx, ['customer' => ['client_ref' => 'ref-same', 'name' => 'Ours', 'phone' => '08059999999']]),
    ]])->assertJsonPath('results.0.status', 'synced');

    expect(PosSale::sole()->customer_id)->not->toBe($theirs->id)
        ->and(PosSale::sole()->customer->vendor_id)->toBe($ctx['vendor']->id);
});

it('never lets a bad customer stop a sale', function (mixed $id, mixed $customer) {
    $ctx = tillSignedIn();

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        tillCustomerSale($ctx, ['customer_id' => $id, 'customer' => $customer]),
        tillCustomerSale($ctx),
    ]])->assertOk()->assertJsonPath('results.0.status', 'synced')->assertJsonPath('results.1.status', 'synced');
})->with([
    'an id nobody has'      => [999999, null],
    'an id that is not one' => ['abc', null],
    'an array for an id'    => [[1, 2], null],
    'text for a customer'   => [null, 'Ada'],
    'no name'               => [null, ['client_ref' => 'r', 'phone' => '0803']],
    'nested nonsense'       => [null, ['client_ref' => ['x'], 'name' => ['y'], 'phone' => 5, 'email' => ['z']]],
    'an unreadable number'  => [null, ['client_ref' => 'r', 'name' => 'Odd', 'phone' => '12']],
    'a very long name'      => [null, ['client_ref' => str_repeat('r', 300), 'name' => str_repeat('n', 500), 'phone' => str_repeat('1', 90), 'email' => 'not-an-email']],
]);

it('keeps the sale when working out the customer blows up', function () {
    $ctx = tillSignedIn();
    PosCustomer::creating(fn () => throw new RuntimeException('database having a bad day'));

    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        tillCustomerSale($ctx, ['customer' => ['client_ref' => 'r', 'name' => 'Chidi', 'phone' => '08050000009']]),
    ]])->assertOk()->assertJsonPath('results.0.status', 'synced');

    expect(PosSale::sole()->customer_id)->toBeNull();
});

it('names the customer in the sales history a reprint is built from', function () {
    $ctx = tillSignedIn();
    $this->postJson('/api/pos/sync', ['vendor_id' => $ctx['vendor']->id, 'sales' => [
        tillCustomerSale($ctx, ['customer_id' => $ctx['customer']->id]),
    ]]);
    $ctx['customer']->delete();

    $rows = $this->getJson("/api/pos/sales/history?vendor_id={$ctx['vendor']->id}")->assertOk()->json();

    expect(json_encode($rows))->toContain('Ada Obi');
});

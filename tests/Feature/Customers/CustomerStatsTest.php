<?php

use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Customers\CustomerStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function statsSale(PosCustomer $customer, float $total, string $status = 'completed', $at = null, ?int $vendorId = null): PosSale
{
    return PosSale::create([
        'reference'      => 'POS-'.Str::upper(Str::random(8)),
        'vendor_id'      => $vendorId ?? $customer->vendor_id,
        'cashier_id'     => User::first()->id,
        'customer_id'    => $customer->id,
        'subtotal'       => $total,
        'total'          => $total,
        'payment_method' => 'cash',
        'status'         => $status,
        'completed_at'   => $at ?? now(),
    ]);
}

function statsContext(): array
{
    $owner  = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Stats Shop']);
    $customer = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Ada', 'phone' => '08031234567']);

    return compact('owner', 'vendor', 'customer');
}

it('counts completed sales, ignores voided and refunded ones, and nets out partial returns', function () {
    ['vendor' => $vendor, 'customer' => $customer, 'owner' => $owner] = statsContext();

    statsSale($customer, 10000, 'completed', now()->subDays(10));
    statsSale($customer, 5000, 'voided', now()->subDay());
    statsSale($customer, 7000, 'refunded', now()->subDay());
    $partial = statsSale($customer, 8000, 'partial_refund', now()->subDays(3));

    PosReturn::create([
        'reference' => 'RET-1', 'vendor_id' => $vendor->id, 'original_sale_id' => $partial->id,
        'cashier_id' => $owner->id, 'customer_id' => $customer->id, 'return_items' => [],
        'refund_amount' => 3000, 'refund_method' => 'cash',
    ]);

    $stats = CustomerStats::find($vendor->id, $customer->id);

    expect((float) $stats->total_spent)->toBe(15000.0)   // 10,000 + (8,000 − 3,000)
        ->and($stats->visits)->toBe(2)
        ->and($stats->last_visit_at->isSameDay(now()->subDays(3)))->toBeTrue();
});

it('shows what the customer owes from the debt ledger', function () {
    ['vendor' => $vendor, 'customer' => $customer] = statsContext();

    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $vendor->id, 'direction' => 'charge',
        'amount' => 12000, 'occurred_at' => now()->toDateString(),
    ]);
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $vendor->id, 'direction' => 'payment',
        'amount' => -2000, 'occurred_at' => now()->toDateString(),
    ]);

    expect((float) CustomerStats::find($vendor->id, $customer->id)->amount_owed)->toBe(10000.0);
});

it('never counts another vendor\'s sales or customers', function () {
    ['vendor' => $vendor, 'customer' => $customer] = statsContext();
    $other = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Other']);

    statsSale($customer, 4000);
    // A sale stamped with another vendor, pointing at this customer.
    statsSale($customer, 99000, 'completed', null, $other->id);

    expect((float) CustomerStats::find($vendor->id, $customer->id)->total_spent)->toBe(4000.0)
        ->and(CustomerStats::find($other->id, $customer->id))->toBeNull()
        ->and(CustomerStats::query($other->id)->count())->toBe(0);
});

it('lets the list filter and sort on the computed figures', function () {
    ['vendor' => $vendor, 'customer' => $big] = statsContext();
    $small = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Bola', 'phone' => '08059876543']);
    $never = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Chidi']);

    statsSale($big, 50000);
    statsSale($small, 1000);

    expect(CustomerStats::query($vendor->id)->orderByDesc('total_spent')->pluck('name')->all())->toBe(['Ada', 'Bola', 'Chidi'])
        ->and(CustomerStats::query($vendor->id)->where('total_spent', '>', 5000)->pluck('id')->all())->toBe([$big->id])
        ->and(CustomerStats::topSpenderThreshold($vendor->id))->toBe(50000.0);

    $never->delete();

    expect(CustomerStats::query($vendor->id)->count())->toBe(2)
        ->and(CustomerStats::query($vendor->id)->withTrashed()->count())->toBe(3);
});

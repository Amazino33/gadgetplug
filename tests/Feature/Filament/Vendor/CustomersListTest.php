<?php

use App\Filament\Vendor\Resources\Customers\CustomerResource;
use App\Filament\Vendor\Resources\Customers\Pages\ManageCustomers;
use App\Filament\Vendor\Resources\Customers\Pages\ViewCustomer;
use App\Models\PosSale;
use Illuminate\Support\Str;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// The panel's customer list — every customer, not only those who owe.

function customersListVendor(): Vendor
{
    (new VendorPermissionsSeeder())->run();

    $owner  = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Veruzo Superstore']);
    VendorRoles::seedFor($vendor);

    test()->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($vendor);

    return $vendor;
}

test('lists every customer of this shop, with what each owes', function () {
    $vendor = customersListVendor();

    $owes = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Mama Nkechi', 'phone' => '08031234567']);
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $owes->id, 'vendor_id' => $vendor->id, 'direction' => 'charge',
        'amount' => 15000, 'occurred_at' => now()->toDateString(), 'description' => 'Opening balance — import',
    ]);
    $clear = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Emeka Stores']);
    $theirs = PosCustomer::create(['vendor_id' => Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Other'])->id, 'name' => 'Not Mine']);

    Livewire::test(ManageCustomers::class)
        ->assertCanSeeTableRecords([$owes, $clear])
        ->assertCanNotSeeTableRecords([$theirs])
        ->assertSee('₦15,000.00')
        ->set('activeTab', 'owing')
        ->assertCanSeeTableRecords([$owes])
        ->assertCanNotSeeTableRecords([$clear]);
});

test('adds a customer, and refuses a phone number another customer already has', function () {
    $vendor = customersListVendor();
    PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Existing', 'phone' => '08031234567']);

    Livewire::test(ManageCustomers::class)
        ->callAction('create', ['name' => 'Ada', 'phone' => '08059876543'])
        ->assertHasNoActionErrors();

    expect(PosCustomer::where('name', 'Ada')->value('vendor_id'))->toBe($vendor->id);

    Livewire::test(ManageCustomers::class)
        ->callAction('create', ['name' => 'Copy', 'phone' => '08031234567'])
        ->assertHasActionErrors(['phone']);
});

test('is closed to staff with no business seeing customer details', function () {
    $vendor = customersListVendor();

    $member = User::factory()->create();
    $vendor->users()->syncWithoutDetaching([$member->id]);
    setPermissionsTeamId($vendor->id);
    $member->assignRole('member');

    $this->actingAs($member);
    Filament::setTenant($vendor);

    expect(\App\Filament\Vendor\Resources\Customers\CustomerResource::canAccess())->toBeFalse();
});

function customersListSale(PosCustomer $customer, float $total, $at = null, string $status = 'completed'): PosSale
{
    return PosSale::create([
        'reference'      => 'POS-'.Str::upper(Str::random(8)),
        'vendor_id'      => $customer->vendor_id,
        'cashier_id'     => auth()->id(),
        'customer_id'    => $customer->id,
        'subtotal'       => $total,
        'total'          => $total,
        'payment_method' => 'cash',
        'status'         => $status,
        'completed_at'   => $at ?? now(),
    ]);
}

test('sorts by total spent, and the tabs pick out top spenders and lapsed customers', function () {
    $vendor = customersListVendor();

    $big    = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Big', 'phone' => '08030000001']);
    $lapsed = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Lapsed', 'phone' => '08030000002']);
    $new    = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'New', 'phone' => '08030000003']);

    customersListSale($big, 90000);
    customersListSale($lapsed, 2000, now()->subDays(45));
    customersListSale($lapsed, 9999, now()->subDays(2), 'voided');

    $list = Livewire::test(ManageCustomers::class);

    // Biggest spender first, by default.
    expect($list->instance()->getTableRecords()->pluck('name')->all())->toBe(['Big', 'Lapsed', 'New']);

    $list
        ->assertSee('₦90,000.00')
        ->set('activeTab', 'top')
        ->assertCanSeeTableRecords([$big])
        ->assertCanNotSeeTableRecords([$lapsed, $new])
        // A voided visit two days ago does not make them active again.
        ->set('activeTab', 'inactive')
        ->assertCanSeeTableRecords([$lapsed])
        ->assertCanNotSeeTableRecords([$big, $new]);
});

test('searches by phone typed in any format', function () {
    $vendor = customersListVendor();
    $ada  = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Ada', 'phone' => '08031234567']);
    $bola = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Bola', 'phone' => '08059876543']);

    Livewire::test(ManageCustomers::class)
        ->searchTable('+234 803 123 4567')
        ->assertCanSeeTableRecords([$ada])
        ->assertCanNotSeeTableRecords([$bola]);
});

test('refuses the same number written differently, and points to a deleted customer who has it', function () {
    $vendor = customersListVendor();
    PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Existing', 'phone' => '08031234567']);
    PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Gone', 'phone' => '08059876543'])->delete();

    Livewire::test(ManageCustomers::class)
        ->callAction('create', ['name' => 'Copy', 'phone' => '+2348031234567'])
        ->assertHasActionErrors(['phone']);

    Livewire::test(ManageCustomers::class)
        ->callAction('create', ['name' => 'Copy', 'phone' => '08059876543'])
        ->assertHasActionErrors(['phone']);

    Livewire::test(ManageCustomers::class)
        ->callAction('create', ['name' => 'Ada', 'phone' => '+234 802 000 0000'])
        ->assertHasNoActionErrors();

    expect(PosCustomer::where('name', 'Ada')->value('phone'))->toBe('08020000000');
});

test('will not delete a customer who still owes, and deletes one who does not', function () {
    $vendor = customersListVendor();

    $owes = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Owes', 'phone' => '08031234567']);
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $owes->id, 'vendor_id' => $vendor->id, 'direction' => 'charge',
        'amount' => 500, 'occurred_at' => now()->toDateString(),
    ]);
    $clear = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Clear', 'phone' => '08059876543']);

    Livewire::test(ManageCustomers::class)->callTableAction('delete', $owes);
    Livewire::test(ManageCustomers::class)->callTableAction('delete', $clear);

    expect($owes->fresh()->trashed())->toBeFalse()
        ->and($clear->fresh()->trashed())->toBeTrue();
});

test('deleting and editing points belong to managers, not to staff who only chase debts', function () {
    $vendor = customersListVendor();

    $keeper = User::factory()->create();
    $vendor->users()->syncWithoutDetaching([$keeper->id]);
    setPermissionsTeamId($vendor->id);
    $keeper->assignRole('storekeeper');
    $this->actingAs($keeper);

    expect(CustomerResource::canAccess())->toBeTrue()
        ->and(CustomerResource::canManage())->toBeFalse()
        ->and(CustomerResource::canDeleteCustomers())->toBeFalse();

    $admin = User::factory()->create();
    $vendor->users()->syncWithoutDetaching([$admin->id]);
    $admin->assignRole('store_admin');
    $this->actingAs($admin);

    expect(CustomerResource::canManage())->toBeTrue()
        ->and(CustomerResource::canDeleteCustomers())->toBeTrue();
});

test('the profile shows the customer\'s figures and purchases, and no other shop\'s customer', function () {
    $vendor = customersListVendor();
    $ada = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Ada Obi', 'phone' => '08031234567']);
    $sale = customersListSale($ada, 12000);
    customersListSale($ada, 8000);

    Livewire::test(ViewCustomer::class, ['record' => $ada->id])
        ->assertOk()
        ->assertSee('Ada Obi')
        ->assertSee('₦20,000.00')   // total spent
        ->assertSee('₦10,000.00')   // average basket
        ->assertSee($sale->reference)
        ->call('setTab', 'items')
        ->assertOk()
        ->call('setTab', 'account')
        ->assertSee('Nothing on this customer\'s account yet.', escape: false);

    $theirs = PosCustomer::create([
        'vendor_id' => Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Other'])->id,
        'name' => 'Not Mine',
    ]);

    Livewire::test(ViewCustomer::class, ['record' => $theirs->id])->assertNotFound();
});

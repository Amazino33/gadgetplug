<?php

use App\Filament\Vendor\Resources\CustomerDebts\CustomerDebtResource;
use App\Filament\Vendor\Resources\CustomerDebts\Pages\ListCustomerDebts;
use App\Filament\Vendor\Resources\CustomerDebts\Widgets\DebtsNeedingReview;
use App\Filament\Vendor\Widgets\CustomerDebtOverview;
use App\Livewire\Vendor\HomeDashboard;
use App\Models\DebtToReview;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ActiveStore;
use App\Services\Customers\UnknownCustomerDebts;
use App\Services\Pos\CustomerDebtService;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

// A debt always belongs to a real, named customer. When a sale arrives without
// one, the sale is kept and a manager is asked; nobody is ever made up.

function creditSync(array $ctx, array $sale = []): array
{
    return ['vendor_id' => $ctx['vendor']->id, 'sales' => [array_merge([
        'offline_id'      => 'till-'.uniqid('', true),
        'customer_id'     => null,
        'items'           => [[
            'product_id' => $ctx['product']->id, 'product_name' => 'Credit Widget',
            'unit_price' => 10000.0, 'quantity' => 2, 'total' => 20000.0,
        ]],
        'total'           => 20000.0,
        'vat_amount'      => 0,
        'payment_method'  => 'debt',
        'amount_tendered' => 0,
        'completed_at'    => now()->toDateTimeString(),
        'payments'        => null,
    ], $sale)]];
}

/** A shop with one credit sale nobody is named for, its owner on the panel. */
function brokenCreditSale(array $sale = []): array
{
    $ctx = debtTenderContext();
    (new VendorPermissionsSeeder())->run();
    VendorRoles::seedFor($ctx['vendor']);
    Sanctum::actingAs($ctx['owner']);

    test()->postJson('/api/pos/sync', creditSync($ctx, $sale))->assertOk()->assertJsonPath('results.0.status', 'synced');
    $ctx['sale'] = PosSale::latest('id')->first();
    $ctx['debt'] = DebtToReview::where('pos_sale_id', $ctx['sale']->id)->sole();

    onPanel($ctx['vendor'], $ctx['owner']);

    return $ctx;
}

function onPanel(Vendor $vendor, User $user): void
{
    test()->actingAs($user, 'web');
    Livewire::withoutLazyLoading();
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($vendor);
    setPermissionsTeamId($vendor->id);
}

function reviewStaff(array $ctx, string $role, Store $store): User
{
    $user = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$user->id]);
    setPermissionsTeamId($ctx['vendor']->id);
    $user->assignRole($role);
    $user->stores()->syncWithoutDetaching([$store->id]);

    return $user;
}

// ── What puts a debt there, and what does not ───────────────────────────────

it('creates the new customer of an offline credit sale exactly once, and owes it to them', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $payload = creditSync($ctx, ['customer' => ['client_ref' => 'ref-1', 'name' => 'Chidi', 'phone' => '+234 805 000 0009']]);

    $this->postJson('/api/pos/sync', $payload)->assertJsonPath('results.0.status', 'synced');
    $this->postJson('/api/pos/sync', $payload)->assertJsonPath('results.0.status', 'duplicate');

    $chidi = PosCustomer::where('phone', '08050000009')->sole();

    expect(app(CustomerDebtService::class)->outstanding($chidi->id))->toBe(20000.0)
        ->and(DebtToReview::count())->toBe(0);
});

it('owes an offline credit sale to the customer who already has that number', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $this->postJson('/api/pos/sync', creditSync($ctx, ['customer' => ['client_ref' => 'ref-1', 'name' => 'ada', 'phone' => '2348031234567']]))
        ->assertJsonPath('results.0.status', 'synced');

    expect(app(CustomerDebtService::class)->outstanding($ctx['customer']->id))->toBe(20000.0)
        ->and(PosCustomer::count())->toBe(1)
        ->and(DebtToReview::count())->toBe(0);
});

it('fills in the phone number an offline debt was given for someone who had none', function (string $sent, ?string $had, ?string $after) {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $halima = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Halima', 'phone' => $had]);

    $this->postJson('/api/pos/sync', creditSync($ctx, ['customer_id' => $halima->id, 'customer' => ['client_ref' => null, 'name' => 'Halima', 'phone' => $sent]]))
        ->assertJsonPath('results.0.status', 'synced');

    expect($halima->fresh()->phone)->toBe($after)
        ->and(app(CustomerDebtService::class)->outstanding($halima->id))->toBe(20000.0)
        ->and(PosCustomer::count())->toBe(2)
        ->and(DebtToReview::count())->toBe(0);
})->with([
    'had none'                 => ['+234 806 000 0005', null, '08060000005'],
    'had one already'          => ['08060000005', '08060000006', '08060000006'],
    'the number is Ada\'s'     => ['08031234567', null, null],
    'not a number'             => ['12', null, null],
]);

it('keeps a credit sale with no usable customer for review', function (mixed $customer) {
    ['sale' => $sale, 'debt' => $debt] = brokenCreditSale(['customer' => $customer]);

    expect($sale->customer_id)->toBeNull()
        ->and($debt->owed())->toBe(20000.0)
        ->and(PosCustomer::count())->toBe(1)
        ->and(PosCustomerLedgerEntry::count())->toBe(0);
})->with([
    'nothing sent'     => [null],
    'nonsense'         => ['Ada'],
    'no phone'         => [['client_ref' => 'r', 'name' => 'Halima', 'phone' => null]],
    'unreadable phone' => [['client_ref' => 'r', 'name' => 'Halima', 'phone' => '12']],
    'no name'          => [['client_ref' => 'r', 'name' => ' ', 'phone' => '08050000009']],
]);

it('only the unpaid part of a split sale needs review, and cash with nobody named never does', function () {
    ['debt' => $debt] = $ctx = brokenCreditSale(['payment_method' => 'split', 'amount_tendered' => 20000, 'payments' => [
        ['method' => 'cash', 'amount' => 5000], ['method' => 'debt', 'amount' => 15000],
    ]]);

    $this->postJson('/api/pos/sync', creditSync($ctx, ['payment_method' => 'cash', 'amount_tendered' => 20000]))->assertJsonPath('results.0.status', 'synced');

    expect((float) $debt->amount)->toBe(15000.0)->and(DebtToReview::count())->toBe(1);
});

it('refuses an online debt from a customer nobody could call', function (?string $phone) {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    DB::table('pos_customers')->where('id', $ctx['customer']->id)->update(['phone' => $phone]);

    $this->postJson('/api/pos/sales', debtSalePayload($ctx))->assertStatus(422)
        ->assertJsonPath('errors.customer_id.0', "Add the customer's name and phone to record a debt.");
})->with([null, '', 'n/a']);

// ── Being told, and putting it right ────────────────────────────────────────

it('shows a red alert on the dashboard and at the top of Customer Debts, and nothing when all is well', function () {
    $ctx = brokenCreditSale(['customer' => ['name' => 'Halima', 'phone' => '12']]);

    Livewire::test(HomeDashboard::class)->assertSee('1 debt needs a customer')->assertSeeHtml('bg-red-600');
    Livewire::test(CustomerDebtOverview::class)->assertSee('1 debt needs a customer');
    Livewire::test(ListCustomerDebts::class)->assertSeeLivewire(DebtsNeedingReview::class);
    Livewire::test(DebtsNeedingReview::class)->assertSee('1 debt needs a customer')
        ->assertSee($ctx['sale']->reference)->assertSee('Halima · 12')->assertSee('Assign to customer');
    expect(CustomerDebtResource::getNavigationBadge())->toBe('1');

    $this->postJson('/api/pos/sync', creditSync($ctx));
    onPanel($ctx['vendor'], $ctx['owner']);
    Livewire::test(HomeDashboard::class)->assertSee('2 debts need a customer');

    DebtToReview::query()->update(['assigned_at' => now()]);
    Livewire::test(HomeDashboard::class)->assertDontSee('a customer');
    Livewire::test(ListCustomerDebts::class)->assertDontSeeLivewire(DebtsNeedingReview::class);
});

it('moves the debt to the customer a manager picks, and records who and when', function () {
    $ctx = brokenCreditSale();
    $manager = reviewStaff($ctx, 'store_admin', $ctx['store']);
    onPanel($ctx['vendor'], $manager);
    ActiveStore::set($ctx['vendor'], $manager, $ctx['store']->id);

    Livewire::test(DebtsNeedingReview::class)
        ->callTableAction('assign', $ctx['debt'], ['customer_id' => $ctx['customer']->id])
        ->assertHasNoTableActionErrors()
        ->assertDispatched('debt-assigned');

    $debt = $ctx['debt']->fresh();
    $entry = PosCustomerLedgerEntry::sole();
    $log = Activity::where('description', 'Debt assigned to a customer')->sole();

    expect($debt->assigned_customer_id)->toBe($ctx['customer']->id)
        ->and($debt->assigned_by)->toBe($manager->id)
        ->and($debt->assigned_at)->not->toBeNull()
        ->and($entry->pos_customer_id)->toBe($ctx['customer']->id)
        ->and((float) $entry->amount)->toBe(20000.0)
        ->and($ctx['sale']->fresh()->customer_id)->toBe($ctx['customer']->id)
        ->and(CustomerDebtResource::needsReviewLabel())->toBeNull()
        ->and($log->causer_id)->toBe($manager->id)
        ->and((int) $log->vendor_id)->toBe($ctx['vendor']->id)
        ->and($log->properties['customer'])->toBe('Ada Obi (08031234567)');

    // They are now in the normal list of people who owe.
    Livewire::test(ListCustomerDebts::class)->assertCanSeeTableRecords([$ctx['customer']]);
});

it('adds a new customer while assigning, or finds the one with that number', function (string $phone, bool $isNew) {
    $ctx = brokenCreditSale();

    Livewire::test(DebtsNeedingReview::class)
        ->mountTableAction('assign', $ctx['debt'])
        ->callFormComponentAction('customer_id', 'createOption', ['name' => 'Efe', 'phone' => $phone], formName: 'mountedActionSchema0')
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $customer = $ctx['sale']->fresh()->customer;

    expect($customer->is($ctx['customer']))->toBe(! $isNew)
        ->and(PosCustomer::count())->toBe($isNew ? 2 : 1)
        ->and(app(CustomerDebtService::class)->outstanding($customer->id))->toBe(20000.0);
})->with([['+234 806 000 0001', true], ['+234 803 123 4567', false]]);

it('takes off what was returned while it waited, and forgets a voided sale', function () {
    $ctx = brokenCreditSale();
    $this->postJson("/api/pos/sales/{$ctx['sale']->id}/return", [
        'items' => [['product_id' => $ctx['product']->id, 'quantity' => 1]], 'refund_method' => 'store_credit',
    ])->assertSuccessful();

    expect($ctx['debt']->fresh()->owed())->toBe(10000.0);

    app(\App\Actions\Pos\AssignDebtToCustomerAction::class)->execute($ctx['debt'], $ctx['customer'], $ctx['owner']);
    expect(app(CustomerDebtService::class)->outstanding($ctx['customer']->id))->toBe(10000.0);

    $this->postJson('/api/pos/sync', creditSync($ctx));
    $second = PosSale::latest('id')->first();
    $this->postJson("/api/pos/sales/{$second->id}/void", ['reason' => 'Mistake'])->assertSuccessful();

    onPanel($ctx['vendor'], $ctx['owner']);
    expect(CustomerDebtResource::needsReviewLabel())->toBeNull();
    app(\App\Actions\Pos\AssignDebtToCustomerAction::class)->execute(DebtToReview::latest('id')->first(), $ctx['customer'], $ctx['owner']);
})->throws(RuntimeException::class, 'voided');

it('never marks a debt as assigned without moving it', function () {
    $ctx = brokenCreditSale();
    DB::table('pos_sale_payments')->where('pos_sale_id', $ctx['sale']->id)->delete();

    expect(fn () => app(\App\Actions\Pos\AssignDebtToCustomerAction::class)->execute($ctx['debt'], $ctx['customer'], $ctx['owner']))->toThrow(RuntimeException::class)
        ->and($ctx['debt']->fresh()->assigned_at)->toBeNull()
        ->and($ctx['sale']->fresh()->customer_id)->toBeNull();
});

it('finds a customer to assign to however the number is typed', function (string $typed, array $found) {
    $ctx = debtTenderContext();
    PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Bola', 'phone' => '08050000001']);

    expect(PosCustomer::where('vendor_id', $ctx['vendor']->id)->matching($typed)->pluck('name')->all())->toBe($found);
})->with([
    ['+234803', ['Ada Obi']], ['234 803 12', ['Ada Obi']], ['0803', ['Ada Obi']], ['31234', ['Ada Obi']],
    ['ada', ['Ada Obi']], ['bo', ['Bola']], ['0809', []],
]);

it('sends the shop\'s own customers with the box, so searching them asks the server nothing', function () {
    $ctx = brokenCreditSale();
    PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'No Phone']);
    Filament::setTenant(null, isQuiet: true);
    $rival = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Rival']);
    PosCustomer::create(['vendor_id' => $rival->id, 'name' => 'Not Yours', 'phone' => '08030000001']);
    onPanel($ctx['vendor'], $ctx['owner']);

    Livewire::test(DebtsNeedingReview::class)
        ->mountTableAction('assign', $ctx['debt'])
        ->assertFormFieldExists('customer_id', 'mountedActionSchema0', fn ($field) => $field->getOptions() === [$ctx['customer']->id => 'Ada Obi · 08031234567']
            && ! $field->hasDynamicSearchResults() && ! $field->hasDynamicOptions());
});

it('can be assigned once, to one of this shop\'s customers who has a phone', function () {
    $ctx = brokenCreditSale();
    $assign = app(\App\Actions\Pos\AssignDebtToCustomerAction::class);
    Filament::setTenant(null, isQuiet: true);
    $rival = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Rival']);
    $theirs = PosCustomer::create(['vendor_id' => $rival->id, 'name' => 'Not Yours', 'phone' => '08030000001']);
    $noPhone = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'No Phone']);
    onPanel($ctx['vendor'], $ctx['owner']);

    expect(fn () => $assign->execute($ctx['debt'], $theirs, $ctx['owner']))->toThrow(RuntimeException::class)
        ->and(fn () => $assign->execute($ctx['debt'], $noPhone, $ctx['owner']))->toThrow(RuntimeException::class, 'phone');

    Livewire::test(DebtsNeedingReview::class)->callTableAction('assign', $ctx['debt'], ['customer_id' => $theirs->id]);
    expect(PosCustomerLedgerEntry::count())->toBe(0);

    $assign->execute($ctx['debt'], $ctx['customer'], $ctx['owner']);
    expect(fn () => $assign->execute($ctx['debt'], $ctx['customer'], $ctx['owner']))->toThrow(RuntimeException::class, 'already')
        ->and(PosCustomerLedgerEntry::count())->toBe(1);

    // And a sale that names somebody can never be handed to somebody else.
    expect(fn () => PosSale::namingCustomer(fn () => $ctx['sale']->fresh()->update(['customer_id' => $noPhone->id])))->toThrow(LogicException::class);
});

// ── Whose they are to see ───────────────────────────────────────────────────

it('shows a debt only to its own shop, and to staff only at their own branch', function () {
    $ctx = brokenCreditSale();
    $branch = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Second Branch']);

    Filament::setTenant(null, isQuiet: true);
    $rivalOwner = User::factory()->create();
    $rival = Vendor::create(['user_id' => $rivalOwner->id, 'name' => 'Rival']);
    onPanel($rival, $rivalOwner);
    expect(CustomerDebtResource::needsReview()->count())->toBe(0);
    Livewire::test(HomeDashboard::class)->assertDontSee('needs a customer');

    Filament::setTenant(null, isQuiet: true);
    $here = reviewStaff($ctx, 'storekeeper', $ctx['store']);
    onPanel($ctx['vendor'], $here);
    ActiveStore::set($ctx['vendor'], $here, $ctx['store']->id);
    expect(CustomerDebtResource::needsReview()->count())->toBe(1);
    // They are told, but saying who owes it is a manager's call.
    Livewire::test(DebtsNeedingReview::class)->assertTableActionHidden('assign', $ctx['debt']);

    Filament::setTenant(null, isQuiet: true);
    $there = reviewStaff($ctx, 'storekeeper', $branch);
    onPanel($ctx['vendor'], $there);
    ActiveStore::set($ctx['vendor'], $there, $branch->id);
    expect(CustomerDebtResource::needsReview()->count())->toBe(0);
});

// ── Debts from before ───────────────────────────────────────────────────────

it('moves debts off "Unknown customer", leaving any that was paid towards', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);
    $unknown = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Unknown Customer', 'phone' => '08050000001']);
    $paying = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'unknown customer', 'phone' => '08050000002']);
    foreach ([$unknown, $paying, $ctx['customer']] as $c) {
        $this->postJson('/api/pos/sync', creditSync($ctx, ['customer_id' => $c->id]))->assertJsonPath('results.0.status', 'synced');
    }
    PosCustomerLedgerEntry::create(['pos_customer_id' => $paying->id, 'vendor_id' => $ctx['vendor']->id, 'direction' => 'payment', 'amount' => -100, 'occurred_at' => now()]);

    expect(app(UnknownCustomerDebts::class)->move())->toBe(['moved' => 1, 'left' => 1])
        ->and(app(UnknownCustomerDebts::class)->move()['moved'])->toBe(0);

    $debt = DebtToReview::sole();
    expect($debt->owed())->toBe(20000.0)->and($debt->sale->customer_id)->toBeNull()->and($unknown->fresh()->trashed())->toBeTrue();

    app(\App\Actions\Pos\AssignDebtToCustomerAction::class)->execute($debt, $ctx['customer'], $ctx['owner']);
    expect(app(CustomerDebtService::class)->outstanding($ctx['customer']->id))->toBe(40000.0);
});

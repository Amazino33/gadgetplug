<?php

// Phase 2 of the monthly store statement: who may see a statement, and of
// which branch — by page, by direct address, and for the existing settlement
// and account-close documents.

use App\Actions\Cash\GenerateSettlementStatementAction;
use App\Filament\Pages\MonthlyStatements;
use App\Filament\Vendor\Pages\MonthlyStatement;
use App\Models\Store;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/../Cash/Helpers.php';

uses(RefreshDatabase::class);

/** handoffContext() plus a second branch, and a manager at the first one. */
function p2AccessContext(): array
{
    $ctx = handoffContext();
    $ctx['other'] = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Second Branch', 'slug' => 'second-branch']);

    setPermissionsTeamId($ctx['vendor']->id);
    $ctx['collector']->givePermissionTo(['view_monthly_statement', 'view_store_settlement']);

    return $ctx;
}

function p2VendorPanel(array $ctx, User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
    setPermissionsTeamId($ctx['vendor']->id);
}

test('the owner and a permitted manager may open the statement; a storekeeper may not', function () {
    $ctx = p2AccessContext();

    p2VendorPanel($ctx, $ctx['owner']);
    expect(MonthlyStatement::canAccess())->toBeTrue();

    p2VendorPanel($ctx, $ctx['collector']);
    expect(MonthlyStatement::canAccess())->toBeTrue();

    p2VendorPanel($ctx, $ctx['keeper']);
    expect(MonthlyStatement::canAccess())->toBeFalse()
        ->and(MonthlyStatement::shouldRegisterNavigation())->toBeFalse();
});

test('a storekeeper cannot reach the statement page by its address', function () {
    $ctx = p2AccessContext();
    p2VendorPanel($ctx, $ctx['owner']);
    $url = MonthlyStatement::getUrl(tenant: $ctx['vendor']);

    expect($this->actingAs($ctx['keeper'])->get($url)->isOk())->toBeFalse();

    // The same address works for the owner: the refusal is the gate, not a bad URL.
    // …and renders the whole draft for the default branch and last month.
    $this->actingAs($ctx['owner'])->get($url)
        ->assertOk()
        ->assertSee('Monthly Statement')
        ->assertSee('Data health')
        ->assertSee('Shop sales per day')
        ->assertSee('Stock per product');
});

test('the storekeeper role does not get the statement by default; managers do', function () {
    expect(\App\Services\VendorRoles::rolesWith('view_monthly_statement'))->toBe(['store_admin', 'inventory_manager']);
});

test('a manager sees only the branches they work at, even with another id put in the form', function () {
    $ctx = p2AccessContext();
    p2VendorPanel($ctx, $ctx['collector']);

    $page = Livewire::test(MonthlyStatement::class);

    expect(array_keys($page->instance()->branchOptions()))->toBe([$ctx['store']->id]);

    $page->set('filters', ['store_id' => $ctx['other']->id, 'period_type' => 'month', 'month' => '2026-11']);

    expect($page->instance()->store())->toBeNull()
        ->and($page->instance()->statement())->toBeNull();

    $page->set('filters', ['store_id' => $ctx['store']->id, 'period_type' => 'month', 'month' => array_key_first(MonthlyStatement::monthOptions())]);

    expect($page->instance()->statement()['meta']['store']['id'])->toBe($ctx['store']->id);
});

test('picking another branch in the Branch box shows that branch, whatever the branch switcher says', function () {
    $ctx = p2AccessContext();
    p2VendorPanel($ctx, $ctx['owner']);
    \App\Services\ActiveStore::set($ctx['vendor'], $ctx['owner'], $ctx['store']->id);

    $page = Livewire::test(MonthlyStatement::class)
        ->assertSet('filters.store_id', $ctx['store']->id)
        ->assertSee($ctx['store']->name.' · '.$ctx['vendor']->name);

    $page->set('filters.store_id', $ctx['other']->id)
        ->assertHasNoErrors()
        ->assertSet('filters.store_id', $ctx['other']->id)
        ->assertSee('Second Branch · '.$ctx['vendor']->name)
        ->assertDontSee($ctx['store']->name.' · '.$ctx['vendor']->name);
});

test('the admin statement page is for platform staff only', function () {
    $ctx = p2AccessContext();

    // Platform roles live outside any vendor's team; the fixture above left the
    // team set to the vendor.
    setPermissionsTeamId(null);
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $url = MonthlyStatements::getUrl();

    $this->actingAs($admin)->get($url)->assertOk()->assertSee('Monthly Statements');
    expect($this->actingAs($ctx['owner'])->get($url)->isOk())->toBeFalse();
});

test('a settlement statement of another branch is refused by its address; of your own branch it opens', function () {
    $ctx = p2AccessContext();

    $theirs = app(GenerateSettlementStatementAction::class)->execute($ctx['owner'], $ctx['other'], now()->subMonth(), now()->addDay());
    $mine = app(GenerateSettlementStatementAction::class)->execute($ctx['owner'], $ctx['store'], now()->subMonth(), now()->addDay());

    $refused = $this->actingAs($ctx['collector'])->get(route('settlement.show', $theirs));
    expect($refused->isOk())->toBeFalse();
    $refused->assertDontSee($theirs->reference);
    expect($this->actingAs($ctx['collector'])->get(route('settlement.pdf', $theirs))->isOk())->toBeFalse();

    $this->actingAs($ctx['collector'])->get(route('settlement.show', $mine))->assertOk()->assertSee($mine->reference);

    // The owner reads every branch.
    $this->actingAs($ctx['owner'])->get(route('settlement.show', $theirs))->assertOk();
});

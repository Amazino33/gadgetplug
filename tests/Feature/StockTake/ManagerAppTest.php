<?php

use App\Models\StockTakeResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

require_once __DIR__ . '/Helpers.php';
require_once __DIR__ . '/StockTakePlanningHelpers.php';
require_once __DIR__ . '/StockTakeApprovalHelpers.php';

uses(RefreshDatabase::class);

/**
 * The Stock Take app for managers: one answer loads the whole screen, and
 * every decision answers with the rows it changed and fresh figures.
 */

function maUrl(array $ctx, $st, string $path = ''): string
{
    return "/stock-take/{$ctx['vendor']->slug}/api/manage/{$st->id}{$path}";
}

/** Two products counted and handed in: milk 48 of 50, sugar 31 of 30. */
function maScenario(): array
{
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct();
    $sugar = stProduct($ctx, 'Dangote Sugar', 30);
    stMap($ctx, $aisle, $sugar);
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$aisle, $milk, 48], [$aisle, $sugar, 31]]);

    return [$ctx, $st, $task, $milk, $sugar, stResultFor($task, $milk), stResultFor($task, $sugar)];
}

test('the app page opens for a manager, with where to go back', function () {
    [$ctx, $st] = maScenario();

    $this->withoutVite()->actingAs($ctx['owner'])
        ->get("/stock-take/{$ctx['vendor']->slug}/manage/{$st->id}")
        ->assertOk()
        ->assertSee('stock-take-manager-root', false)
        // The classic page, one tap away (written into the app's settings as JSON).
        ->assertSee(str_replace('/', '\/', "/plug/{$ctx['vendor']->slug}/stock-takes/{$st->id}"), false);
});

test('one answer carries the whole screen: figures, counts and every result', function () {
    [$ctx, $st, $task, $milk, $sugar, $milkR, $sugarR] = maScenario();

    $data = $this->actingAs($ctx['owner'])->getJson(maUrl($ctx, $st, '/board'))->assertOk()->json();

    expect($data['overview']['counts']['decide'])->toBe(2)
        ->and($data['overview']['progress']['counted'])->toBe(2)
        ->and($data['overview']['money'])->not->toBeNull()
        ->and(collect($data['rows'])->pluck('id')->sort()->values()->all())->toBe(collect([$milkR->id, $sugarR->id])->sort()->values()->all());

    $row = collect($data['rows'])->firstWhere('id', $milkR->id);
    expect($row['counted'])->toEqual(48)
        ->and($row['books'])->toEqual(50)
        ->and($row['gap'])->toEqual(-2)
        ->and($row['aisles'])->toBe(['Aisle 2'])
        ->and($row['canDecide'])->toBeTrue()
        ->and($row['value'])->toEqual(-2000.0);
});

test('a storekeeper (who does not run stock takes) is kept out', function () {
    [$ctx, $st] = maScenario();

    $this->actingAs($ctx['keeperB'])->getJson(maUrl($ctx, $st, '/board'))->assertForbidden();
});

test('without cost prices there are no naira figures', function () {
    [$ctx, $st] = maScenario();
    setPermissionsTeamId($ctx['vendor']->id);
    $manager = User::factory()->create();
    $ctx['vendor']->users()->attach($manager->id);
    $manager->stores()->attach($ctx['store']->id);
    $role = Role::create(['name' => 'st-' . uniqid(), 'guard_name' => 'web', 'team_id' => $ctx['vendor']->id]);
    $role->givePermissionTo('manage_stock_takes');
    $manager->assignRole($role);

    $data = $this->actingAs($manager)->getJson(maUrl($ctx, $st, '/board'))->assertOk()->json();

    expect($data['overview']['money'])->toBeNull()
        ->and(collect($data['rows'])->pluck('value')->filter()->all())->toBe([]);
});

test('approving corrects stock and answers with the row as it is now', function () {
    [$ctx, $st, $task, $milk, $sugar, $milkR] = maScenario();

    $data = $this->actingAs($ctx['owner'])
        ->postJson(maUrl($ctx, $st, "/results/{$milkR->id}/approve"))
        ->assertOk()
        ->json();

    expect($data['notice']['message'])->toBe('Approved — stock corrected')
        ->and(collect($data['rows'])->firstWhere('id', $milkR->id)['status'])->toBe(StockTakeResult::STATUS_APPROVED)
        ->and($data['overview']['counts']['decide'])->toBe(1)
        ->and(stShelf($ctx, $milk))->toBe(48);
});

test('rejecting leaves stock alone', function () {
    [$ctx, $st, $task, $milk, $sugar, $milkR] = maScenario();

    $this->actingAs($ctx['owner'])->postJson(maUrl($ctx, $st, "/results/{$milkR->id}/reject"))->assertOk();

    expect($milkR->fresh()->status)->toBe(StockTakeResult::STATUS_REJECTED)
        ->and(stShelf($ctx, $milk))->toBe(50);
});

test('the owner who counted it must say why', function () {
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct();
    $task->update(['assigned_to' => $ctx['owner']->id]);
    stCountAndHandIn($ctx, $task, $ctx['owner'], [[$aisle, $milk, 48]]);
    $r = stResultFor($task, $milk);

    $this->actingAs($ctx['owner'])->postJson(maUrl($ctx, $st, "/results/{$r->id}/approve"))->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->actingAs($ctx['owner'])->postJson(maUrl($ctx, $st, "/results/{$r->id}/approve"), ['note' => 'Only me in today'])->assertOk();

    expect($r->fresh()->status)->toBe(StockTakeResult::STATUS_APPROVED);
});

test('ticked ones are approved together', function () {
    [$ctx, $st, $task, $milk, $sugar, $milkR, $sugarR] = maScenario();

    $data = $this->actingAs($ctx['owner'])
        ->postJson(maUrl($ctx, $st, '/decide'), ['ids' => [$milkR->id, $sugarR->id], 'approve' => true])
        ->assertOk()->json();

    expect($data['notice']['message'])->toBe('2 approved')
        ->and(stShelf($ctx, $milk))->toBe(48)
        ->and(stShelf($ctx, $sugar))->toBe(31);
});

test('recount: offers only people who did not count it, then sends it', function () {
    [$ctx, $st, $task, $milk, $sugar, $milkR] = maScenario();

    $people = $this->actingAs($ctx['owner'])
        ->getJson(maUrl($ctx, $st, '/recount-people?ids[]=' . $milkR->id))
        ->assertOk()->json('people');

    expect(collect($people)->pluck('id'))->toContain($ctx['keeperB']->id)
        ->and(collect($people)->pluck('id'))->not->toContain($ctx['keeperA']->id);

    $data = $this->actingAs($ctx['owner'])
        ->postJson(maUrl($ctx, $st, '/recount'), ['ids' => [$milkR->id], 'assigned_to' => $ctx['keeperB']->id])
        ->assertOk()->json();

    expect($milkR->fresh()->status)->toBe(StockTakeResult::STATUS_SENT_TO_RECOUNT)
        ->and($data['overview']['counts']['recounting'])->toBe(1);
});

test('the story of a count comes as the classic page draws it', function () {
    [$ctx, $st, $task, $milk, $sugar, $milkR] = maScenario();

    $html = $this->actingAs($ctx['owner'])->getJson(maUrl($ctx, $st, "/results/{$milkR->id}/story"))->assertOk()->json('html');

    expect($html)->toContain('The books said')->toContain('2 missing');
});

test('another shop\'s stock take is not found', function () {
    [$ctx, $st] = maScenario();
    [$other, , , $otherSt] = stOneProduct();

    $this->actingAs($ctx['owner'])->getJson("/stock-take/{$ctx['vendor']->slug}/api/manage/{$otherSt->id}/board")->assertNotFound();
});

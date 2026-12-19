<?php

use App\Actions\CashUp\ReopenCashUpAction;
use App\Filament\Vendor\Resources\CashUps\Pages\ListCashUps;
use App\Models\CashUpRectification;
use App\Models\PosSession;
use App\Models\PosZReport;
use App\Models\User;
use App\Services\Cash\ZReportWriter;
use App\Support\Pos\BusinessDate;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/../Cash/Helpers.php';

uses(RefreshDatabase::class);

function reopenPanel(array $ctx, User $user): void
{
    cashRoles($ctx['vendor']);
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
}

function reopenManager(array $ctx): User
{
    cashRoles($ctx['vendor']);
    $manager = User::factory()->create(['name' => 'Manager']);
    $ctx['vendor']->users()->syncWithoutDetaching([$manager->id]);
    setPermissionsTeamId($ctx['vendor']->id);
    $manager->assignRole('store_admin');

    return $manager;
}

/** Today's day, cashed up and waiting for review. */
function cashedUpToday(array $ctx, array $over = []): PosSession
{
    return closeCashUp(
        openCashUp($ctx, ['business_date' => BusinessDate::today()]),
        array_merge([
            'counted_cash' => 95000, 'expected_cash' => 100000, 'cash_variance' => -5000,
            'counted_terminal' => 4000, 'expected_terminal' => 4000, 'terminal_variance' => 0,
            'close_idempotency_key' => 'cashup-close-first',
            'notes' => 'counted in a rush',
        ], $over),
    );
}

// ── The action ───────────────────────────────────────────────────────────────

test('a manager puts today back to trading, with the count set aside', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);
    app(ZReportWriter::class)->write($session);
    expect(PosZReport::where('pos_session_id', $session->id)->exists())->toBeTrue();

    app(ReopenCashUpAction::class)->execute($session, $manager, 'Ended the day by mistake');

    $session->refresh();

    expect($session->status)->toBe(PosSession::STATUS_OPEN)
        ->and((float) $session->opening_float)->toBe(20000.0)
        ->and($session->counted_cash)->toBeNull()
        ->and($session->expected_cash)->toBeNull()
        ->and($session->cash_variance)->toBeNull()
        ->and($session->breakdown)->toBeNull()
        ->and($session->closed_at)->toBeNull()
        ->and($session->close_idempotency_key)->toBeNull()
        ->and($session->reopened_by)->toBe($manager->id)
        ->and($session->reopen_reason)->toBe('Ended the day by mistake')
        ->and($session->reopened_at)->not->toBeNull()
        // The slip for the count set aside would go on reporting its shortage.
        ->and(PosZReport::where('pos_session_id', $session->id)->exists())->toBeFalse();

    $log = Activity::where('description', 'Reopened till session')->latest('id')->first();

    expect($log->causer_id)->toBe($manager->id)
        ->and($log->properties['reason'])->toBe('Ended the day by mistake')
        ->and((float) $log->properties['set_aside']['counted_cash'])->toBe(95000.0)
        ->and((float) $log->properties['set_aside']['cash_variance'])->toBe(-5000.0);
});

test('the till can then cash up again, measured afresh', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);

    app(ReopenCashUpAction::class)->execute($session, $manager, 'Ended the day by mistake');

    $ctx['vendor']->users()->syncWithoutDetaching([$ctx['cashier']->id]);
    Sanctum::actingAs($ctx['cashier']);

    $this->postJson("/api/pos/sessions/{$session->id}/close", [
        'vendor_id' => $ctx['vendor']->id,
        'counted_cash' => 20000,
        'counted_terminal' => 0,
        'idempotency_key' => 'cashup-close-second',
        'business_date' => BusinessDate::today(),
    ])->assertOk();

    expect($session->refresh()->status)->toBe(PosSession::STATUS_PENDING_REVIEW)
        ->and((float) $session->counted_cash)->toBe(20000.0)
        ->and($session->close_idempotency_key)->toBe('cashup-close-second');
});

test('the till hears about it from the day it already asks for', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);

    $ctx['vendor']->users()->syncWithoutDetaching([$ctx['cashier']->id]);
    Sanctum::actingAs($ctx['cashier']);
    $before = $this->getJson('/api/pos/sessions/active?vendor_id='.$ctx['vendor']->id)->json('session');

    app(ReopenCashUpAction::class)->execute($session, $manager, 'Ended the day by mistake');

    $after = $this->getJson('/api/pos/sessions/active?vendor_id='.$ctx['vendor']->id)->json('session');

    expect($before)->toBeNull()
        ->and($after['id'])->toBe($session->id)
        ->and($after['status'])->toBe('open')
        ->and($after['reopen_reason'])->toBe('Ended the day by mistake');
});

test('an approved day stays approved', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);
    $session->update(['status' => PosSession::STATUS_APPROVED]);

    expect(fn () => app(ReopenCashUpAction::class)->execute($session, $manager, 'please'))
        ->toThrow(RuntimeException::class, 'approved');

    expect($session->refresh()->status)->toBe(PosSession::STATUS_APPROVED);
});

test('a past day stays as it was counted', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx, []);
    PosSession::whereKey($session->id)->update(['business_date' => '2026-01-05']);

    expect(fn () => app(ReopenCashUpAction::class)->execute($session->refresh(), $manager, 'please'))
        ->toThrow(RuntimeException::class, 'Only today');
});

test('a day with an explained difference cannot be reopened', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);

    CashUpRectification::create([
        'pos_session_id' => $session->id,
        'vendor_id' => $ctx['vendor']->id,
        'kind' => CashUpRectification::KIND_EXPENSE,
        'amount' => 1000,
        'from_tender' => 'cash',
        'created_by' => $manager->id,
    ]);

    expect(fn () => app(ReopenCashUpAction::class)->execute($session, $manager, 'please'))
        ->toThrow(RuntimeException::class, 'explained');
});

test('a cashier cannot reopen their own day', function () {
    $ctx = cashUpContext();
    $session = cashedUpToday($ctx, ['cashier_id' => $ctx['owner']->id]);

    expect(fn () => app(ReopenCashUpAction::class)->execute($session, $ctx['owner'], 'my mistake'))
        ->toThrow(RuntimeException::class, 'your own day');
});

test('someone who is not a manager cannot reopen anyone\'s day', function () {
    $ctx = cashUpContext();
    $session = cashedUpToday($ctx);
    $colleague = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$colleague->id]);

    expect(fn () => app(ReopenCashUpAction::class)->execute($session, $colleague, 'helping out'))
        ->toThrow(RuntimeException::class, 'Only a manager');
});

test('a reason is required', function () {
    $ctx = cashUpContext();
    $session = cashedUpToday($ctx);

    expect(fn () => app(ReopenCashUpAction::class)->execute($session, $ctx['owner'], '  '))
        ->toThrow(RuntimeException::class, 'Say why');
});

// ── The button ───────────────────────────────────────────────────────────────

test('a manager reopens a day from End of Day Record', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);
    reopenPanel($ctx, $manager);

    Livewire::test(ListCashUps::class)
        ->assertTableActionVisible('reopen', $session)
        ->callTableAction('reopen', $session, ['reason' => 'Ended the day by mistake'])
        ->assertHasNoTableActionErrors();

    expect($session->refresh()->status)->toBe(PosSession::STATUS_OPEN);
});

test('the owner gets the button too', function () {
    $ctx = cashUpContext();
    $session = cashedUpToday($ctx);
    reopenPanel($ctx, $ctx['owner']);

    Livewire::test(ListCashUps::class)->assertTableActionVisible('reopen', $session);
});

test('the button is not offered on an approved day', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);
    $session->update(['status' => PosSession::STATUS_APPROVED]);
    reopenPanel($ctx, $manager);

    Livewire::test(ListCashUps::class)
        ->filterTable('status', PosSession::STATUS_APPROVED)
        ->assertTableActionHidden('reopen', $session);
});

test('a cashier is not offered the button on their own day', function () {
    $ctx = cashUpContext();
    $session = cashedUpToday($ctx);
    reopenPanel($ctx, $ctx['cashier']);

    Livewire::test(ListCashUps::class)->assertTableActionHidden('reopen', $session);
});

test('the card says who reopened the day and why', function () {
    $ctx = cashUpContext();
    $manager = reopenManager($ctx);
    $session = cashedUpToday($ctx);
    app(ReopenCashUpAction::class)->execute($session, $manager, 'Ended the day by mistake');
    reopenPanel($ctx, $manager);

    Livewire::test(ListCashUps::class)
        ->filterTable('status', PosSession::STATUS_OPEN)
        ->assertSee('Reopened by Manager')
        ->assertSee('Ended the day by mistake');
});

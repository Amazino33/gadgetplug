<?php

// Phase 3 of the monthly statement: copying handovers in from the paper cash book.

use App\Actions\Cash\CashBackfillWindowAction;
use App\Actions\Cash\RecordPastHandoverAction;
use App\Actions\Cash\ResolveCashSubmissionAction;
use App\Actions\Cash\SubmitCashAction;
use App\Filament\Vendor\Resources\CashSubmissions\Pages\ListCashSubmissions;
use App\Models\CashSubmission;
use App\Models\Store;
use App\Models\User;
use App\Services\Cash\CashBackfillRules;
use App\Services\Cash\CashDrawer;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\StatementPeriod;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/Helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-10 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** A branch with a storekeeper (keeper), a cash receiver (collector) and the owner. */
function bkShop(): array
{
    return handoffContext();
}

function bkCopy(array $ctx, string $date, float $amount, array $over = []): CashSubmission
{
    return app(RecordPastHandoverAction::class)->execute(
        recorder: $over['recorder'] ?? $ctx['keeper'],
        store: $over['store'] ?? $ctx['store'],
        handedBy: $over['handed_by'] ?? $ctx['keeper'],
        date: $date,
        amount: $amount,
        handedTo: array_key_exists('handed_to', $over) ? $over['handed_to'] : $ctx['collector'],
        handedToName: $over['handed_to_name'] ?? null,
        note: $over['note'] ?? null,
    );
}

/** A live handover recorded at a given moment (UTC). */
function bkLive(array $ctx, string $atUtc, float $amount = 10000): CashSubmission
{
    Carbon::setTestNow($atUtc);
    $submission = app(SubmitCashAction::class)->execute($ctx['keeper'], $ctx['collector'], $ctx['store'], $amount, 'as counted');
    Carbon::setTestNow('2026-12-10 10:00:00');

    return $submission;
}

// ── Recording ───────────────────────────────────────────────────────────────

test('a book line becomes a pending handover on the book\'s Lagos day, with no expected figure', function () {
    $ctx = bkShop();

    $row = bkCopy($ctx, '2026-11-30', 45000, ['note' => 'Book p.12']);

    expect($row->status)->toBe(CashSubmission::STATUS_PENDING)
        ->and($row->source)->toBe(CashSubmission::SOURCE_BACKFILL)
        ->and($row->expected_amount)->toBeNull()
        ->and($row->variance())->toBeNull()
        ->and($row->recorded_by)->toBe($ctx['keeper']->id)
        ->and($row->received_by)->toBe($ctx['collector']->id)
        ->and($row->reason)->toBe('Book p.12')
        // Midday in Lagos on the 30th; typed in on 10 December.
        ->and($row->handed_at->toDateTimeString())->toBe('2026-11-30 11:00:00')
        ->and($row->created_at->toDateString())->toBe('2026-12-10');
});

test('the receiver can be named as the book writes them when they have no account', function () {
    $ctx = bkShop();

    $row = bkCopy($ctx, '2026-11-05', 20000, ['handed_to' => null, 'handed_to_name' => 'Oga Emeka']);

    expect($row->received_by)->toBeNull()->and($row->receiverName())->toBe('Oga Emeka');
});

test('a live handover is unchanged: handed when recorded, no source to explain', function () {
    $ctx = bkShop();

    $row = bkLive($ctx, '2026-12-01 09:15:00', 5000);

    expect($row->source)->toBe(CashSubmission::SOURCE_LIVE)
        ->and($row->handed_at->toDateTimeString())->toBe('2026-12-01 09:15:00')
        ->and($row->expected_amount)->not->toBeNull();
});

test('the same book line cannot be copied in twice', function () {
    $ctx = bkShop();
    bkCopy($ctx, '2026-11-05', 20000);

    expect(fn () => bkCopy($ctx, '2026-11-05', 20000))->toThrow(RuntimeException::class, 'already copied in');

    // A second, different handover that day is fine.
    expect(bkCopy($ctx, '2026-11-05', 7000)->exists)->toBeTrue();
});

test('only people allowed at that branch can copy the book in', function () {
    $ctx = bkShop();

    // The collector may receive cash but not copy the book.
    expect(fn () => bkCopy($ctx, '2026-11-05', 1000, ['recorder' => $ctx['collector']]))
        ->toThrow(AuthorizationException::class);

    // A storekeeper at another branch cannot reach this one.
    $other = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Other branch']);
    $stranger = User::factory()->create();
    $stranger->stores()->attach($other->id);
    $ctx['vendor']->users()->syncWithoutDetaching([$stranger->id]);
    setPermissionsTeamId($ctx['vendor']->id);
    $stranger->assignRole('storekeeper');

    expect(fn () => bkCopy($ctx, '2026-11-05', 1000, ['recorder' => $stranger]))
        ->toThrow(AuthorizationException::class);
});

test('the owner cannot be the one the book says handed the cash over', function () {
    $ctx = bkShop();

    expect(fn () => bkCopy($ctx, '2026-11-05', 1000, ['handed_by' => $ctx['owner']]))
        ->toThrow(RuntimeException::class, 'owner');
});

// ── Which days ──────────────────────────────────────────────────────────────

test('a branch with no live handovers can copy in any past day, never a future one', function () {
    $ctx = bkShop();

    expect(CashBackfillRules::refusal($ctx['store'], '2026-01-15'))->toBeNull()
        ->and(CashBackfillRules::refusal($ctx['store'], '2026-12-10'))->toBeNull()
        ->and(CashBackfillRules::refusal($ctx['store'], '2026-12-11'))->toContain('not happened yet');
});

test('book lines are refused from the first live handover on, unless the owner opens the days', function () {
    $ctx = bkShop();

    // First live handover: 00:30 on 20 Nov in Lagos (23:30 UTC on the 19th).
    bkLive($ctx, '2026-11-19 23:30:00');

    expect(CashBackfillRules::firstLiveDate($ctx['store']))->toBe('2026-11-20')
        ->and(bkCopy($ctx, '2026-11-19', 3000)->exists)->toBeTrue()
        ->and(fn () => bkCopy($ctx, '2026-11-20', 3000))->toThrow(RuntimeException::class, 'ask the owner')
        ->and(fn () => bkCopy($ctx, '2026-11-25', 3000))->toThrow(RuntimeException::class, 'ask the owner');

    // Only the owner can open days.
    expect(fn () => app(CashBackfillWindowAction::class)->open($ctx['keeper'], $ctx['store'], '2026-11-24', '2026-11-26', 7))
        ->toThrow(RuntimeException::class, 'Only the owner');

    $window = app(CashBackfillWindowAction::class)->open($ctx['owner'], $ctx['store'], '2026-11-24', '2026-11-26', 3, 'Book has the 25th');

    expect(bkCopy($ctx, '2026-11-25', 3000)->exists)->toBeTrue()
        // Outside the opened days it is still refused.
        ->and(fn () => bkCopy($ctx, '2026-11-27', 3000))->toThrow(RuntimeException::class, 'ask the owner');

    // Closed early: refused again.
    app(CashBackfillWindowAction::class)->close($ctx['owner'], $window);
    expect(fn () => bkCopy($ctx, '2026-11-24', 3000))->toThrow(RuntimeException::class, 'ask the owner');

    // And a window that ran out of time no longer opens anything.
    app(CashBackfillWindowAction::class)->open($ctx['owner'], $ctx['store'], '2026-11-24', '2026-11-26', 1);
    Carbon::setTestNow('2026-12-11 10:00:01');
    expect(fn () => bkCopy($ctx, '2026-11-24', 3000))->toThrow(RuntimeException::class, 'ask the owner');
});

// ── Confirming ──────────────────────────────────────────────────────────────

test('only the owner confirms or disputes a book line, not the receiver it names', function () {
    $ctx = bkShop();
    $row = bkCopy($ctx, '2026-11-05', 20000);
    $resolve = app(ResolveCashSubmissionAction::class);

    expect(fn () => $resolve->confirm($row, $ctx['collector']))->toThrow(RuntimeException::class, 'Only the owner')
        ->and(fn () => $resolve->confirm($row, $ctx['keeper']))->toThrow(RuntimeException::class, 'Only the owner');

    $confirmed = $resolve->confirm($row, $ctx['owner']);

    expect($confirmed->status)->toBe(CashSubmission::STATUS_CONFIRMED)
        ->and($confirmed->reviewed_by)->toBe($ctx['owner']->id)
        // The receiver stays as the book named them.
        ->and($confirmed->received_by)->toBe($ctx['collector']->id)
        ->and(fn () => $resolve->confirm($confirmed, $ctx['owner']))->toThrow(RuntimeException::class, 'already been answered');
});

test('the owner can dispute a book line, and only the owner settles it', function () {
    $ctx = bkShop();
    $row = bkCopy($ctx, '2026-11-05', 20000);
    $resolve = app(ResolveCashSubmissionAction::class);

    $disputed = $resolve->dispute($row, $ctx['owner'], 'I only got 15k that day', 15000);

    expect($disputed->status)->toBe(CashSubmission::STATUS_DISPUTED)
        ->and(fn () => $resolve->settle($disputed, $ctx['collector'], CashSubmission::OUTCOME_WRITTEN_OFF, 'x'))
        ->toThrow(RuntimeException::class, 'Only the owner');

    expect($resolve->settle($disputed, $ctx['owner'], CashSubmission::OUTCOME_CHARGED, 'Agreed')->status)
        ->toBe(CashSubmission::STATUS_RESOLVED);
});

test('a waiting book line does not clear what the cashier holds; confirmed, it does', function () {
    $ctx = bkShop();   // the keeper rang a 50,000 cash sale
    $vendorId = $ctx['vendor']->id;

    expect(CashDrawer::expectedFrom($vendorId, $ctx['store']->id, $ctx['keeper']->id))->toBe(50000.0);

    $row = bkCopy($ctx, '2026-12-09', 30000);

    expect(CashDrawer::expectedFrom($vendorId, $ctx['store']->id, $ctx['keeper']->id))->toBe(50000.0);

    app(ResolveCashSubmissionAction::class)->confirm($row, $ctx['owner']);

    expect(CashDrawer::expectedFrom($vendorId, $ctx['store']->id, $ctx['keeper']->id))->toBe(20000.0);
});

// ── The statement ───────────────────────────────────────────────────────────

test('the statement shows expected, book and confirmed per day and flags the days that disagree', function () {
    $ctx = bkShop();
    $at = fn (string $utc) => ['completed_at' => Carbon::parse($utc, 'UTC')];

    cashSale($ctx['vendor'], $ctx['store'], $ctx['keeper']->id, ['total' => 40000] + $at('2026-11-03 10:00'));
    cashSale($ctx['vendor'], $ctx['store'], $ctx['keeper']->id, ['total' => 25000] + $at('2026-11-04 10:00'));
    cashSale($ctx['vendor'], $ctx['store'], $ctx['keeper']->id, ['total' => 10000] + $at('2026-11-06 10:00'));

    $resolve = app(ResolveCashSubmissionAction::class);
    $resolve->confirm(bkCopy($ctx, '2026-11-03', 40000), $ctx['owner']);   // matches, confirmed
    bkCopy($ctx, '2026-11-04', 25000);                                       // matches, waiting for the owner
    $resolve->confirm(bkCopy($ctx, '2026-11-05', 5000), $ctx['owner']);    // no takings that day
    // 6 Nov: cash taken, nothing in the book.

    $s = app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
    $days = collect($s['cash_days']['days'])->keyBy('date');

    expect($days['2026-11-03'])->toMatchArray(['expected' => 40000.0, 'book' => 40000.0, 'confirmed' => 40000.0, 'disagrees' => []])
        ->and($days['2026-11-04'])->toMatchArray(['expected' => 25000.0, 'book' => 25000.0, 'book_pending' => 25000.0, 'confirmed' => 0.0, 'disagrees' => ['recorded_vs_confirmed']])
        ->and($days['2026-11-05'])->toMatchArray(['expected' => 0.0, 'book' => 5000.0, 'confirmed' => 5000.0, 'disagrees' => ['expected_vs_recorded']])
        ->and($days['2026-11-06'])->toMatchArray(['expected' => 10000.0, 'book' => 0.0, 'confirmed' => 0.0, 'disagrees' => ['expected_vs_recorded']])
        ->and($days['2026-11-07']['disagrees'])->toBe([])
        ->and($s['cash_days']['totals']['days_disagreeing'])->toBe(3)
        ->and($s['summary']['cash']['book'])->toMatchArray([
            'entries' => 3, 'total' => 70000.0, 'pending' => 1, 'pending_amount' => 25000.0,
            'confirmed' => 2, 'disputed' => 0, 'fully_confirmed' => false,
        ])
        // Waiting for the owner is recorded, not a shortage.
        ->and($s['summary']['cash']['pending_confirmation'])->toBe(25000.0);

    // Health: 6 Nov is missing; 4 Nov is recorded and awaiting confirmation, not missing.
    $check = collect($s['health'])->firstWhere('key', 'cash_days_without_handover');

    expect($check['count'])->toBe(1)
        ->and($check['awaiting_confirmation'])->toBe(1)
        ->and(collect($check['items'])->pluck('status', 'date')->all())->toBe(['2026-11-06' => 'missing', '2026-11-04' => 'awaiting_confirmation'])
        ->and($check['label'])->toContain('awaiting the owner');
});

test('a book line typed in during December still lands in November\'s settlement', function () {
    $ctx = bkShop();
    $row = bkCopy($ctx, '2026-11-15', 12000);
    app(ResolveCashSubmissionAction::class)->confirm($row, $ctx['owner']);

    $november = app(\App\Services\Cash\StoreReconciliation::class)
        ->forStore($ctx['store'], ...array_values(\App\Support\Pos\BusinessDate::rangeFor('2026-11-01', '2026-11-30')));
    $december = app(\App\Services\Cash\StoreReconciliation::class)
        ->forStore($ctx['store'], ...array_values(\App\Support\Pos\BusinessDate::rangeFor('2026-12-01', '2026-12-31')));

    expect($november['cash']['confirmed'])->toBe(12000.0)
        ->and($december['cash']['confirmed'])->toBe(0.0);
});

// ── The blank form and the screen ───────────────────────────────────────────

test('the blank book form has a line per day and no system figures', function () {
    $ctx = bkShop();
    cashSale($ctx['vendor'], $ctx['store'], $ctx['keeper']->id, ['total' => 123456, 'completed_at' => Carbon::parse('2026-11-03 10:00')]);

    $html = view('cash.book-form', [
        'store' => $ctx['store']->load('vendor'),
        'period' => $period = StatementPeriod::month('2026-11'),
        'days' => $period->days(),
    ])->render();

    expect($html)->toContain('Sun 1 Nov 2026')
        ->toContain('Mon 30 Nov 2026')
        ->not->toContain('123,456')
        ->not->toContain('xpected');

    $this->actingAs($ctx['keeper'])->get(route('cash.book-form', [$ctx['store'], '2026-11']))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // The collector cannot copy the book, so cannot print the form either. A
    // refused page load is redirected (bootstrap/app.php), never a PDF.
    $refused = $this->actingAs($ctx['collector'])->get(route('cash.book-form', [$ctx['store'], '2026-11']));

    expect($refused->isOk())->toBeFalse()
        ->and($refused->headers->get('content-type'))->not->toBe('application/pdf');
});

test('the screen offers the storekeeper the book, and the owner the confirm on a book line', function () {
    $ctx = bkShop();
    $row = bkCopy($ctx, '2026-11-05', 20000);

    $panel = function (User $user) use ($ctx) {
        test()->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        Filament::bootCurrentPanel();
        Filament::setTenant($ctx['vendor']);
    };

    $panel($ctx['keeper']);
    Livewire::test(ListCashSubmissions::class)
        ->assertOk()
        ->assertActionVisible('recordPast')
        ->assertActionVisible('bookForm')
        ->assertActionHidden('openDays')
        ->assertSee('From the cash book')
        ->assertTableActionHidden('confirm', $row)
        ->assertTableActionHidden('showCode', $row);

    $panel($ctx['collector']);
    Livewire::test(ListCashSubmissions::class)
        ->assertOk()
        ->assertTableActionHidden('confirm', $row);

    $panel($ctx['owner']);
    Livewire::test(ListCashSubmissions::class)
        ->assertOk()
        ->assertActionVisible('openDays')
        ->assertTableActionVisible('confirm', $row)
        ->callTableAction('confirm', $row);

    expect($row->fresh()->status)->toBe(CashSubmission::STATUS_CONFIRMED);
});

test('copying a line in through the screen records it as pending', function () {
    $ctx = bkShop();

    test()->actingAs($ctx['keeper']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);

    Livewire::test(ListCashSubmissions::class)
        ->callAction('recordPast', [
            'date' => '2026-11-12',
            'handed_by' => $ctx['keeper']->id,
            'amount' => 18000,
            'handed_to' => $ctx['collector']->id,
        ])
        ->assertHasNoActionErrors();

    $row = CashSubmission::backfilled()->sole();

    expect((float) $row->amount)->toBe(18000.0)
        ->and($row->status)->toBe(CashSubmission::STATUS_PENDING)
        ->and($row->handed_at->toDateTimeString())->toBe('2026-11-12 11:00:00');
});

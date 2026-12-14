<?php

// Phase 4 of the monthly store statement: what a finalised copy carries (the
// cash-book lines, line by line), when it is PROVISIONAL, and the PDF.

use App\Actions\Cash\RecordPastHandoverAction;
use App\Actions\Cash\ResolveCashSubmissionAction;
use App\Models\CashSubmission;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\MonthlyStatementPdf;
use App\Services\Statements\StatementPeriod;
use App\Services\Statements\StatementProvisional;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

require_once __DIR__.'/../Cash/Helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-10 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

function p4Copy(array $ctx, string $date, float $amount, string $note): CashSubmission
{
    return app(RecordPastHandoverAction::class)->execute(
        recorder: $ctx['keeper'],
        store: $ctx['store'],
        handedBy: $ctx['keeper'],
        date: $date,
        amount: $amount,
        handedTo: $ctx['collector'],
        note: $note,
    );
}

function p4Statement(array $ctx): array
{
    return app(MonthlyStatementBuilder::class)->build($ctx['store'], StatementPeriod::month('2026-11'));
}

/** A payload with only what StatementProvisional reads, all clear. */
function p4Clear(array $over = []): array
{
    return array_replace_recursive([
        'summary' => [
            'cash' => ['book' => ['entries' => 0, 'pending' => 0, 'pending_amount' => 0, 'disputed' => 0, 'fully_confirmed' => true]],
            'counts' => ['stock_take_pending' => 0, 'legacy_discrepancies' => 0],
        ],
        'health' => [
            ['key' => 'negative_closing', 'label' => 'ok', 'count' => 0, 'severity' => 'ok'],
            ['key' => 'tills_holding_sales', 'label' => 'ok', 'count' => 0, 'severity' => 'ok'],
        ],
    ], $over);
}

// ── Book lines ──────────────────────────────────────────────────────────────

test('the statement lists every cash-book line with where it stands and what the owner wrote', function () {
    $ctx = handoffContext();

    $confirmed = p4Copy($ctx, '2026-11-02', 180000, 'Book p.2');
    p4Copy($ctx, '2026-11-05', 310000, 'Book p.5');
    $disputed = p4Copy($ctx, '2026-11-06', 150000, 'Book p.6');

    app(ResolveCashSubmissionAction::class)->confirm($confirmed, $ctx['owner']);
    app(ResolveCashSubmissionAction::class)->dispute($disputed, $ctx['owner'], 'Only 120k reached me', 120000);

    $lines = collect(p4Statement($ctx)['book_lines'])->keyBy('date');

    expect($lines->keys()->all())->toBe(['2026-11-02', '2026-11-05', '2026-11-06'])
        ->and($lines['2026-11-02'])->toMatchArray(['amount' => 180000.0, 'status' => 'confirmed', 'answered_by' => $ctx['owner']->name, 'staff_note' => 'Book p.2', 'owner_note' => null])
        ->and($lines['2026-11-05'])->toMatchArray(['status' => 'pending', 'answered_by' => null, 'handed_by' => $ctx['keeper']->name, 'handed_to' => $ctx['collector']->name, 'recorded_by' => $ctx['keeper']->name])
        ->and($lines['2026-11-06'])->toMatchArray(['status' => 'disputed', 'owner_note' => 'Only 120k reached me', 'disputed_amount' => 120000.0]);
});

test('live handovers are not book lines', function () {
    $ctx = handoffContext();
    Carbon::setTestNow('2026-11-20 12:00:00');
    app(\App\Actions\Cash\SubmitCashAction::class)->execute($ctx['keeper'], $ctx['collector'], $ctx['store'], 5000, 'as counted');
    Carbon::setTestNow('2026-12-10 10:00:00');

    expect(p4Statement($ctx)['book_lines'])->toBe([]);
});

// ── PROVISIONAL ─────────────────────────────────────────────────────────────

test('unconfirmed book lines make the statement provisional until the owner answers every one', function () {
    $ctx = handoffContext();
    $line = p4Copy($ctx, '2026-11-05', 310000, 'Book p.5');

    $reasons = collect(p4Statement($ctx)['provisional']['reasons'])->keyBy('key');
    expect($reasons)->toHaveKey('book_unconfirmed')
        ->and($reasons['book_unconfirmed']['label'])->toContain('1 waiting (₦310,000.00)');

    app(ResolveCashSubmissionAction::class)->confirm($line, $ctx['owner']);

    expect(collect(p4Statement($ctx)['provisional']['reasons'])->pluck('key'))->not->toContain('book_unconfirmed');
});

test('a disputed book line keeps it provisional until it is settled', function () {
    $assessed = StatementProvisional::assess(p4Clear(['summary' => ['cash' => ['book' => ['entries' => 1, 'disputed' => 1, 'fully_confirmed' => false]]]]));

    expect($assessed['is'])->toBeTrue()
        ->and($assessed['reasons'][0]['label'])->toContain('1 disputed and not settled');
});

test('a clear statement is not provisional', function () {
    expect(StatementProvisional::assess(p4Clear()))->toBe(['is' => false, 'reasons' => []]);
});

test('data-health problems and warnings make it provisional; info lines do not', function () {
    $info = p4Clear(['health' => [['key' => 'negative_closing', 'label' => 'x', 'count' => 0, 'severity' => 'ok'], ['key' => 'tills_holding_sales', 'label' => 'x', 'count' => 0, 'severity' => 'ok']]]);
    $info['health'][] = ['key' => 'cash_days_without_handover', 'label' => '13 days', 'count' => 13, 'severity' => 'info'];

    expect(StatementProvisional::assess($info)['is'])->toBeFalse();

    $warning = p4Clear();
    $warning['health'][0] = ['key' => 'negative_closing', 'label' => '3 products ended below zero', 'count' => 3, 'severity' => 'warning'];
    $warning['health'][] = ['key' => 'refused_offline_sales', 'label' => '1 refused', 'count' => 1, 'severity' => 'problem'];

    $assessed = StatementProvisional::assess($warning);

    expect($assessed['is'])->toBeTrue()
        ->and($assessed['reasons'])->toHaveCount(1)
        ->and($assessed['reasons'][0]['key'])->toBe('data_health')
        ->and($assessed['reasons'][0]['label'])->toContain('2 item(s)')
        ->toContain('products ending below zero (3)')
        ->toContain('refused offline sales still missing (1)');
});

test('count differences awaiting a decision make it provisional', function () {
    $assessed = StatementProvisional::assess(p4Clear(['summary' => ['counts' => ['stock_take_pending' => 2, 'legacy_discrepancies' => 1]]]));

    expect($assessed['reasons'])->toHaveCount(1)
        ->and($assessed['reasons'][0])->toMatchArray(['key' => 'counts_unapproved', 'label' => '3 count difference(s) still waiting for a decision.']);
});

test('tills holding unsynced sales make it provisional, as their own reason and not again as data health', function () {
    $payload = p4Clear();
    $payload['health'][1] = ['key' => 'tills_holding_sales', 'label' => '1 till(s) here last reported 4 sale(s) still waiting to sync — not in these figures yet.', 'count' => 4, 'severity' => 'warning'];

    $assessed = StatementProvisional::assess($payload);

    expect(collect($assessed['reasons'])->pluck('key')->all())->toBe(['tills_unsynced'])
        ->and($assessed['reasons'][0]['label'])->toContain('4 sale(s) still waiting to sync');
});

test('a till that reports unsynced sales at the branch shows up in the built statement as a reason', function () {
    $ctx = handoffContext();
    \App\Models\PosTillSyncState::create([
        'vendor_id' => $ctx['vendor']->id, 'store_id' => $ctx['store']->id, 'user_id' => $ctx['keeper']->id,
        'device_id' => 'till-1', 'pending_sales' => 3, 'reported_at' => now(),
    ]);

    expect(collect(p4Statement($ctx)['provisional']['reasons'])->pluck('key'))->toContain('tills_unsynced');
});

// ── PDF ─────────────────────────────────────────────────────────────────────

test('the PDF carries the PROVISIONAL watermark, its reasons and the book lines with owner notes', function () {
    $ctx = handoffContext();
    $line = p4Copy($ctx, '2026-11-06', 150000, 'Book p.6');
    app(ResolveCashSubmissionAction::class)->dispute($line, $ctx['owner'], 'Only 120k reached me', 120000);

    $s = p4Statement($ctx);
    $doc = ['status' => 'final', 'reference' => 'MS-TEST-1', 'finalised_by' => $ctx['owner']->name, 'finalised_at' => '10 Dec 2026, 11:00am', 'fingerprint' => 'abc'];
    $html = view('statements.monthly-pdf', ['s' => $s, 'doc' => $doc])->render();

    expect($html)->toContain('<div class="watermark">PROVISIONAL</div>')
        ->toContain('Finalised while provisional.')
        ->toContain('Cash-book lines not confirmed by the owner')
        ->toContain('Owner: Only 120k reached me')
        ->toContain('Book: Book p.6')
        ->toContain('MS-TEST-1')
        ->toContain('Checked by the owner');

    $pdf = app(MonthlyStatementPdf::class)->make($s, $doc)->output();
    expect(substr($pdf, 0, 4))->toBe('%PDF');
});

test('a statement with nothing open prints without the watermark', function () {
    $ctx = handoffContext();
    $s = p4Statement($ctx);

    expect($s['provisional']['is'])->toBeFalse();

    $html = view('statements.monthly-pdf', ['s' => $s, 'doc' => ['status' => 'draft']])->render();

    expect($html)->not->toContain('class="watermark"')
        ->toContain('Draft — not finalised')
        ->toContain('A draft, worked out from the records as they stood when printed.');
});

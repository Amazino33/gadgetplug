<?php

// Phase 4: finalising (frozen copies, versions, who may), the owner's note on
// a confirmed cash-book line, and sending the link by WhatsApp (signed,
// store-bound, 14 days, revocable, every send logged).

use App\Actions\Cash\RecordPastHandoverAction;
use App\Actions\Cash\ResolveCashSubmissionAction;
use App\Actions\Statements\FinaliseStatementAction;
use App\Actions\Statements\RevokeStatementLinkAction;
use App\Actions\Statements\SendStatementAction;
use App\Filament\Pages\MonthlyStatements;
use App\Filament\Vendor\Pages\MonthlyStatement;
use App\Models\DeliveryMessage;
use App\Models\FinalisedStatement;
use App\Models\StatementLink;
use App\Models\Store;
use App\Models\User;
use App\Services\Statements\MonthlyStatementBuilder;
use App\Services\Statements\Sending\StatementSender;
use App\Services\Statements\Sending\WhatsAppStatementSender;
use App\Services\Statements\StatementPeriod;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/../Cash/Helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-10 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

function p4sCtx(): array
{
    $ctx = handoffContext();
    setPermissionsTeamId($ctx['vendor']->id);
    $ctx['collector']->givePermissionTo('view_monthly_statement');
    // Platform roles live outside any vendor's team.
    setPermissionsTeamId(null);
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $ctx['admin'] = User::factory()->create(['name' => 'GadgetPlug Admin']);
    $ctx['admin']->assignRole('super_admin');
    setPermissionsTeamId($ctx['vendor']->id);

    return $ctx;
}

function p4sFinalise(array $ctx, ?User $by = null, string $month = '2026-11'): FinalisedStatement
{
    return app(FinaliseStatementAction::class)->execute($by ?? $ctx['owner'], $ctx['store'], StatementPeriod::month($month));
}

function p4sSend(array $ctx, FinalisedStatement $copy, string $to = '0803 123 4567', ?User $by = null): StatementLink
{
    return app(SendStatementAction::class)->execute($by ?? $ctx['owner'], $copy, $to, app(StatementSender::class));
}

function p4sPanel(array $ctx, User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
    setPermissionsTeamId($ctx['vendor']->id);
}

// ── Finalise ────────────────────────────────────────────────────────────────

test('finalising freezes the whole statement with its fingerprint and who finalised it', function () {
    $ctx = p4sCtx();
    $copy = p4sFinalise($ctx);

    expect($copy->version)->toBe(1)
        ->and($copy->reference)->toBe("MS-{$ctx['store']->id}-2026-11-v1")
        ->and($copy->finalised_role)->toBe(FinalisedStatement::ROLE_OWNER)
        ->and($copy->fingerprint)->toBe(hash('sha256', $copy->payload_json))
        ->and($copy->payload())->toHaveKeys(['final_balance', 'book_lines', 'provisional'])
        ->and($copy->payload()['meta']['store']['id'])->toBe($ctx['store']->id);
});

test('finalising again makes version 2; version 1 is kept, marked replaced, and not otherwise changed', function () {
    $ctx = p4sCtx();
    $v1 = p4sFinalise($ctx);
    $json = $v1->payload_json;

    $v2 = p4sFinalise($ctx);
    $v1->refresh();

    expect($v2->version)->toBe(2)
        ->and($v1->isReplaced())->toBeTrue()
        ->and($v1->replaced_by_id)->toBe($v2->id)
        ->and($v1->payload_json)->toBe($json)
        ->and($v2->isReplaced())->toBeFalse();
});

test('a frozen copy cannot be edited or deleted', function () {
    $ctx = p4sCtx();
    $copy = p4sFinalise($ctx);

    expect(fn () => $copy->update(['payload_json' => '{}']))->toThrow(LogicException::class)
        ->and(fn () => $copy->fresh()->delete())->toThrow(LogicException::class);
});

test('finalising is allowed while provisional, and the copy keeps its reasons', function () {
    $ctx = p4sCtx();
    app(RecordPastHandoverAction::class)->execute(recorder: $ctx['keeper'], store: $ctx['store'], handedBy: $ctx['keeper'],
        date: '2026-11-05', amount: 310000, handedTo: $ctx['collector'], note: 'Book p.5');

    $copy = p4sFinalise($ctx);

    expect($copy->is_provisional)->toBeTrue()
        ->and(collect($copy->payload()['provisional']['reasons'])->pluck('key'))->toContain('book_unconfirmed');
});

test('the platform super admin may finalise, and the copy says GadgetPlug admin finalised it', function () {
    $ctx = p4sCtx();
    $copy = p4sFinalise($ctx, $ctx['admin']);

    expect($copy->finalised_role)->toBe(FinalisedStatement::ROLE_PLATFORM_ADMIN)
        ->and($copy->roleLabel())->toBe('GadgetPlug admin');

    $html = view('statements.monthly-pdf', ['s' => $copy->payload(), 'doc' => \App\Services\Statements\StatementDocument::forFinal($copy)])->render();
    expect($html)->toContain('GadgetPlug admin — GadgetPlug Admin');
});

test('a manager who may view the statement may not finalise, send or revoke', function () {
    $ctx = p4sCtx();

    expect(fn () => p4sFinalise($ctx, $ctx['collector']))->toThrow(RuntimeException::class, 'Only the owner or GadgetPlug');

    $copy = p4sFinalise($ctx);
    expect(fn () => p4sSend($ctx, $copy, by: $ctx['collector']))->toThrow(RuntimeException::class);

    $link = p4sSend($ctx, $copy);
    expect(fn () => app(RevokeStatementLinkAction::class)->execute($ctx['collector'], $link))->toThrow(RuntimeException::class);
});

test('a period that has not ended cannot be finalised', function () {
    $ctx = p4sCtx();

    expect(fn () => p4sFinalise($ctx, month: '2026-12'))->toThrow(RuntimeException::class, 'not over yet');
});

// ── Cash-book confirm: owner only, optional note ────────────────────────────

test('the owner may add a note when confirming a cash-book line, and it is on the frozen copy', function () {
    $ctx = p4sCtx();
    $line = app(RecordPastHandoverAction::class)->execute(recorder: $ctx['keeper'], store: $ctx['store'], handedBy: $ctx['keeper'],
        date: '2026-11-05', amount: 310000, handedTo: $ctx['collector'], note: 'Book p.5');

    app(ResolveCashSubmissionAction::class)->confirm($line, $ctx['owner'], '  Counted it myself on the 6th.  ');

    $copy = p4sFinalise($ctx);
    $book = collect($copy->payload()['book_lines'])->firstWhere('id', $line->id);

    expect($book)->toMatchArray(['status' => 'confirmed', 'owner_note' => 'Counted it myself on the 6th.']);
});

test('the super admin cannot confirm a cash-book line: they did not receive that cash', function () {
    $ctx = p4sCtx();
    $line = app(RecordPastHandoverAction::class)->execute(recorder: $ctx['keeper'], store: $ctx['store'], handedBy: $ctx['keeper'],
        date: '2026-11-05', amount: 310000, handedTo: $ctx['collector'], note: 'Book p.5');

    expect(fn () => app(ResolveCashSubmissionAction::class)->confirm($line, $ctx['admin']))
        ->toThrow(RuntimeException::class, 'Only the owner');
});

// ── Send ────────────────────────────────────────────────────────────────────

test('sending logs the send, and the WhatsApp message has the branch, the month and the link — no figures', function () {
    $ctx = p4sCtx();
    $copy = p4sFinalise($ctx);

    $link = p4sSend($ctx, $copy);
    $message = DeliveryMessage::findOrFail($link->delivery_message_id);

    expect($link->recipient)->toBe('2348031234567')
        ->and($link->channel)->toBe('whatsapp')
        ->and($link->sent_by)->toBe($ctx['owner']->id)
        ->and($link->send_status)->toBe('sent')
        ->and($link->expires_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and($message->to_number)->toBe('2348031234567')
        ->and($message->recipient_type)->toBe('statement')
        ->and($message->body)->toContain($ctx['store']->name)
        ->toContain('November 2026')
        ->toContain('/statement/'.$ctx['store']->id.'/'.$link->token)
        ->not->toContain('₦');

    // Nothing in the text but the branch, the period and the link.
    $withoutLink = str_replace(explode("\n", $message->body)[4] ?? '', '', $message->body);
    expect(preg_replace('/November 2026/', '', $withoutLink))->not->toMatch('/\d/');
});

test('a number that is not a phone number is refused before anything is logged', function () {
    $ctx = p4sCtx();
    $copy = p4sFinalise($ctx);

    expect(fn () => p4sSend($ctx, $copy, 'abc'))->toThrow(RuntimeException::class)
        ->and(StatementLink::count())->toBe(0);
});

test('a replaced version cannot be sent', function () {
    $ctx = p4sCtx();
    $v1 = p4sFinalise($ctx);
    p4sFinalise($ctx);

    expect(fn () => p4sSend($ctx, $v1->fresh()))->toThrow(RuntimeException::class, 'newer version');
});

// ── The link ────────────────────────────────────────────────────────────────

test('the link opens the statement and its PDF without logging in, and counts the opens', function () {
    $ctx = p4sCtx();
    $link = p4sSend($ctx, p4sFinalise($ctx));

    $this->get(SendStatementAction::url($link))
        ->assertOk()
        ->assertSee($ctx['store']->name)
        ->assertSee('November 2026')
        ->assertDontSee('A newer version');

    $this->get(SendStatementAction::url($link, 'statements.shared.pdf'))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    expect($link->fresh()->open_count)->toBe(1);
});

test('the link is bound to its branch: the same token under another branch opens nothing', function () {
    $ctx = p4sCtx();
    $link = p4sSend($ctx, p4sFinalise($ctx));
    $other = Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Other', 'slug' => 'other-'.uniqid()]);

    $forged = URL::temporarySignedRoute('statements.shared', $link->expires_at, ['store' => $other->id, 'token' => $link->token]);

    $this->get($forged)->assertNotFound();
});

test('an unsigned or altered address is refused', function () {
    $ctx = p4sCtx();
    $link = p4sSend($ctx, p4sFinalise($ctx));

    $this->get('/statement/'.$ctx['store']->id.'/'.$link->token)->assertForbidden()->assertSee('no longer valid');
    $this->get(SendStatementAction::url($link).'x')->assertForbidden();
});

test('the link stops working after 14 days', function () {
    $ctx = p4sCtx();
    $link = p4sSend($ctx, p4sFinalise($ctx));
    $url = SendStatementAction::url($link);

    Carbon::setTestNow(now()->addDays(14)->addMinute());

    $this->get($url)->assertForbidden()->assertSee('expired or is no longer valid');
});

test('a revoked link stops working at once, and the send stays in the log', function () {
    $ctx = p4sCtx();
    $link = p4sSend($ctx, p4sFinalise($ctx));
    $url = SendStatementAction::url($link);

    app(RevokeStatementLinkAction::class)->execute($ctx['owner'], $link);

    $this->get($url)->assertStatus(410)->assertSee('withdrawn');
    $this->get(SendStatementAction::url($link, 'statements.shared.pdf'))->assertStatus(410);

    expect(StatementLink::find($link->id))->not->toBeNull()
        ->and($link->fresh()->revoked_by)->toBe($ctx['owner']->id);
});

test('a link to version 1 still opens version 1, with a banner saying a newer one exists', function () {
    $ctx = p4sCtx();
    $v1 = p4sFinalise($ctx);
    $link = p4sSend($ctx, $v1);
    p4sFinalise($ctx);

    $this->get(SendStatementAction::url($link))
        ->assertOk()
        ->assertSee($v1->reference)
        ->assertSee('A newer version of this statement exists.');
});

test('the WhatsApp sender is the bound sender, behind the interface', function () {
    expect(app(StatementSender::class))->toBeInstanceOf(WhatsAppStatementSender::class)
        ->and(app(StatementSender::class)->channel())->toBe('whatsapp');
});

// ── The pages ───────────────────────────────────────────────────────────────

test('on the vendor page the owner finalises and sends with a confirm step showing the number', function () {
    $ctx = p4sCtx();
    p4sPanel($ctx, $ctx['owner']);

    $page = Livewire::test(MonthlyStatement::class)
        ->set('filters.store_id', $ctx['store']->id)
        ->set('filters.month', '2026-11')
        ->callAction('finalise')
        ->assertHasNoActionErrors();

    $copy = FinalisedStatement::sole();

    $page->callAction(TestAction::make('send')->arguments(['id' => $copy->id]), data: ['phone' => '08031234567'])
        ->assertActionMounted('confirmSend')
        ->assertMountedActionModalSee('Send to +2348031234567?');

    expect(StatementLink::count())->toBe(0);

    $page->callMountedAction();

    expect(StatementLink::sole()->recipient)->toBe('2348031234567');
});

test('a manager sees the statement and can download it, but no Finalise', function () {
    $ctx = p4sCtx();
    p4sPanel($ctx, $ctx['collector']);

    Livewire::test(MonthlyStatement::class)
        ->set('filters.store_id', $ctx['store']->id)
        ->set('filters.month', '2026-11')
        ->assertActionVisible('downloadDraft')
        ->assertActionHidden('finalise');
});

test('GadgetPlug finalises from the admin Monthly Statements page', function () {
    $ctx = p4sCtx();
    test()->actingAs($ctx['admin']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(MonthlyStatements::class)
        ->set('filters.vendor_id', $ctx['vendor']->id)
        ->set('filters.store_id', $ctx['store']->id)
        ->set('filters.month', '2026-11')
        ->callAction('finalise')
        ->assertHasNoActionErrors();

    expect(FinalisedStatement::sole()->finalised_role)->toBe(FinalisedStatement::ROLE_PLATFORM_ADMIN);
});

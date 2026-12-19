<?php

use App\Filament\Vendor\Pages\MonthlyStatement;
use App\Filament\Vendor\Resources\ApprovedAdjustments\ApprovedAdjustmentResource;
use App\Filament\Vendor\Resources\ApprovedAdjustments\Pages\ListApprovedAdjustments;
use App\Models\DeliveryMessage;
use App\Models\MessageTemplate;
use App\Models\StockTake;
use App\Models\StockTakeResult;
use App\Models\StockTakeTask;
use App\Models\User;
use App\Models\VendorNotificationSetting;
use App\Services\ActiveStore;
use App\Services\Messaging\DailySummaryNotifier;
use App\Services\StockTake\StockTakeAccess;
use App\Services\StockTake\StockTakeBoard;
use App\Services\StockTake\StockTakeCodes;
use App\Services\StockTake\StockTakeMessages;
use App\Services\StockTake\StockTakeSchedules;
use App\Services\Statements\StatementHealthChecks;
use App\Services\Statements\StatementPeriod;
use App\Services\Statements\StatementRedFlags;
use Database\Seeders\MessageTemplateSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

require_once __DIR__ . '/Helpers.php';
require_once __DIR__ . '/StockTakePlanningHelpers.php';
require_once __DIR__ . '/StockTakeApprovalHelpers.php';

uses(RefreshDatabase::class);

/**
 * Phase 5b: who decides counts (managers and the owner; the owner's own
 * count with a note, flagged; "above ₦X needs the owner"; the platform admin
 * view only), the Approved adjustments history, the confirmed-by-a-count
 * data health, one-click "count these products", and the WhatsApp reminders.
 */

beforeEach(function () {
    config(['services.messaging.whatsapp_driver' => 'log_null', 'services.messaging.sms_driver' => 'log_null']);
});

afterEach(fn () => Carbon::setTestNow());

function fbSuperAdmin(): User
{
    $admin = User::factory()->create();
    setPermissionsTeamId(null);
    $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));

    return $admin;
}

/** Phones for everyone in the context, and the owner's WhatsApp. */
function fbPhones(array $ctx): void
{
    $ctx['owner']->update(['phone' => '08030000000']);
    $ctx['admin']->update(['phone' => '08030000001']);
    $ctx['keeperA']->update(['phone' => '08030000002']);
    $ctx['keeperB']->update(['phone' => '08030000003']);
    VendorNotificationSetting::forVendor($ctx['vendor'])->update(['owner_whatsapp' => '08039999999']);
}

function fbMessages(string $type): \Illuminate\Support\Collection
{
    return DeliveryMessage::where('template_key', StockTakeMessages::KEYS[$type])->orderBy('id')->get();
}

/** One product, 50 on the books at ₦1,000, counted 47 by $who ('owner' or 'admin'). */
function fbCountedBy(string $who): array
{
    $ctx = stockTakeContext();
    $milk = stProduct($ctx, 'Peak Milk', 50);
    $aisle = stAisle($ctx, 'Aisle 2');
    stMap($ctx, $aisle, $milk);
    $st = stOpen($ctx);

    if ($who === 'admin') {
        setPermissionsTeamId($ctx['vendor']->id);
        $ctx['admin']->givePermissionTo('perform_stock_takes');
    }

    $task = stPlanner()->assignCount($ctx['admin'], $st, [$aisle->id], $ctx[$who], null);
    stCountAndHandIn($ctx, $task, $ctx[$who], [[$aisle, $milk, 47]]);

    return [$ctx, $milk, $st, stResultFor($task, $milk)];
}

/** The owner counts the product themselves: a result only someone else, or the owner with a note, may decide. */
function fbOwnersOwnCount(): array
{
    return fbCountedBy('owner');
}

// ── Who decides ────────────────────────────────────────────────────────────

test('the platform admin sees counts but cannot approve, reject, recount or approve in bulk', function () {
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct();
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$aisle, $milk, 48]]);
    $result = stResultFor($task, $milk);
    $admin = fbSuperAdmin();

    expect(StockTakeAccess::canManage($admin, $ctx['vendor']->id, $ctx['store']->id))->toBeTrue()
        ->and(StockTakeAccess::canDecide($admin, $result))->toBeFalse()
        ->and(StockTakeAccess::canAct($admin, $ctx['vendor']->id, $ctx['store']->id))->toBeFalse();

    expect(fn () => stApprover()->approve($admin, $result))->toThrow(AuthorizationException::class, StockTakeAccess::VIEW_ONLY);
    expect(fn () => stApprover()->reject($admin, $result))->toThrow(AuthorizationException::class);
    expect(fn () => stApprover()->sendToRecount($admin, collect([$result]), $ctx['keeperB'], null))->toThrow(AuthorizationException::class);
    expect(stApprover()->approveAllUnflagged($admin, $st->id))->toBe(['approved' => 0, 'left' => 1]);

    $row = collect((new StockTakeBoard($admin))->rows($st))->firstWhere('id', $result->id);

    expect($row['canDecide'])->toBeFalse()
        ->and($row['canRecount'])->toBeFalse()
        ->and($row['whyNot'])->toBe(StockTakeAccess::VIEW_ONLY)
        ->and($result->fresh()->status)->toBe(StockTakeResult::STATUS_PENDING);
});

test('a manager decides counts others made, never their own', function () {
    [$ctx, $milk, $st, $result] = fbCountedBy('admin');

    expect(StockTakeAccess::canDecide($ctx['admin'], $result))->toBeFalse()
        ->and(StockTakeAccess::whyCannotDecide($ctx['admin'], $result))->toContain('You counted this product');
    expect(fn () => stApprover()->approve($ctx['admin'], $result, 'I am sure'))->toThrow(AuthorizationException::class);

    // The owner, who did not count it, decides it without a note.
    stApprover()->approve($ctx['owner'], $result);
    expect($result->fresh()->status)->toBe('approved')
        ->and($result->fresh()->decided_own_count)->toBeFalse();
});

test('the owner may approve their own count only with a note, and it is marked and flagged', function () {
    [$ctx, $milk, $st, $result] = fbOwnersOwnCount();

    expect(StockTakeAccess::canDecide($ctx['owner'], $result))->toBeTrue()
        ->and(StockTakeAccess::needsOverrideNote($ctx['owner'], $result))->toBeTrue();
    expect(fn () => stApprover()->approve($ctx['owner'], $result))->toThrow(ValidationException::class);

    Carbon::setTestNow('2026-11-26 11:00:00');
    stApprover()->approve($ctx['owner'], $result, 'Counted it myself, no one else in');
    $result->refresh();

    expect($result->status)->toBe('approved')
        ->and($result->decided_own_count)->toBeTrue()
        ->and($result->override_note)->toBe('Counted it myself, no one else in');

    $flag = app(StatementRedFlags::class)->ownCountApprovals($ctx['store'], StatementPeriod::month('2026-11'));

    expect($flag['count'])->toBe(1)
        ->and($flag['units'])->toBe(-3)
        ->and($flag['items'][0]['by'])->toBe($ctx['owner']->name)
        ->and($flag['items'][0]['description'])->toContain('Counted it myself')
        ->and(app(StatementRedFlags::class)->for($ctx['store'], StatementPeriod::month('2026-11')))->toHaveKey('own_count_approvals');

    $row = collect((new StockTakeBoard($ctx['owner']))->rows($st))->firstWhere('id', $result->id);
    expect($row['ownCount'])->toBeTrue();
});

test('with "above ₦X needs the owner" set, a bigger difference waits for the owner; smaller ones and the setting off do not', function () {
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct();
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$aisle, $milk, 48]]);   // −2 × ₦1,000 = ₦2,000
    $result = stResultFor($task, $milk);

    // Off by default: the manager decides.
    expect(StockTakeAccess::canDecide($ctx['admin'], $result))->toBeTrue();

    $ctx['vendor']->update(['stock_take_owner_above' => 1500]);
    $result = $result->fresh();

    expect(StockTakeAccess::needsOwner($result))->toBeTrue()
        ->and(StockTakeAccess::whyCannotDecide($ctx['admin'], $result))->toBe('Worth more than ₦1,500.00: the owner decides this one.')
        ->and(StockTakeAccess::canDecide($ctx['owner'], $result))->toBeTrue();
    expect(fn () => stApprover()->approve($ctx['admin'], $result))->toThrow(AuthorizationException::class);
    expect(stApprover()->approveAllUnflagged($ctx['admin'], $st->id))->toBe(['approved' => 0, 'left' => 1]);

    $row = collect((new StockTakeBoard($ctx['admin']))->rows($st))->firstWhere('id', $result->id);
    expect($row['canDecide'])->toBeFalse()->and($row['whyNot'])->toContain('the owner decides');

    // ₦2,000 is not above ₦2,000.
    $ctx['vendor']->update(['stock_take_owner_above' => 2000]);
    expect(StockTakeAccess::canDecide($ctx['admin'], $result->fresh()))->toBeTrue();

    $ctx['vendor']->update(['stock_take_owner_above' => 1500]);
    stApprover()->approve($ctx['owner'], $result->fresh());
    expect($result->fresh()->status)->toBe('approved');
});

// ── Approved adjustments history ───────────────────────────────────────────

test('the owner sees every approved adjustment with counter, approver and note; staff without the permission do not', function () {
    [$ctx, $milk, $st, $result] = fbOwnersOwnCount();
    stApprover()->approve($ctx['owner'], $result, 'Only me on shift');

    test()->actingAs($ctx['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::setTenant($ctx['vendor']);
    setPermissionsTeamId($ctx['vendor']->id);

    expect(ApprovedAdjustmentResource::canAccess())->toBeTrue();

    Livewire::test(ListApprovedAdjustments::class)
        ->assertCanSeeTableRecords([$result])
        ->assertSee('approved own count')
        ->assertSee('Only me on shift')
        ->assertSee('−₦3,000.00');

    test()->actingAs($ctx['admin']);
    expect(ApprovedAdjustmentResource::canAccess())->toBeFalse();

    $ctx['admin']->givePermissionTo('view_approved_adjustments');
    expect(ApprovedAdjustmentResource::canAccess())->toBeTrue();
});

// ── Data health: confirmed by a count, and "Count these products" ──────────

test('an approved count confirms stock with no record: the warning clears, and comes back if the gap changes', function () {
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct();   // 50 on the shelf, no movement record
    $checks = app(StatementHealthChecks::class);

    expect($checks->unexplainedStock($ctx['store'])['count'])->toBe(1);

    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$aisle, $milk, 50]]);
    stApprover()->approve($ctx['admin'], stResultFor($task, $milk));

    $check = $checks->unexplainedStock($ctx['store']);
    expect(stResultFor($task, $milk)->unexplained_qty)->toBe(50)
        ->and($check['count'])->toBe(0)
        ->and($check['confirmed'])->toBe(1)
        ->and($check['severity'])->toBe('ok')
        ->and($check['label'])->toContain('confirmed by an approved count')
        ->and($checks->unexplainedProductIds($ctx['store']))->toBe([]);

    // Stock moves with no record again: a warning again.
    DB::table('product_store_stock')->where('product_id', $milk->id)->update(['quantity' => 44]);

    expect($checks->unexplainedStock($ctx['store'])['count'])->toBe(1);
});

test('"Count these products" opens a count of exactly those products, or feeds the open one', function () {
    $ctx = stockTakeContext();
    $a = stProduct($ctx, 'Unrecorded A', 5);
    $b = stProduct($ctx, 'Unrecorded B', 7);
    $ids = app(StatementHealthChecks::class)->unexplainedProductIds($ctx['store']);

    expect($ids)->toEqualCanonicalizing([$a->id, $b->id]);

    $done = app(StockTakeSchedules::class)->countNow($ctx['store'], $ctx['admin'], $ids, 'Stock with no record');
    $st = $done['stock_take'];

    expect($done['products_added'])->toBe(2)
        ->and($st->schedule_id)->toBeNull()
        ->and($st->scope_product_ids)->toEqualCanonicalizing([$a->id, $b->id])
        ->and($done['tasks'])->toHaveCount(1)
        ->and($done['tasks'][0]->assigned_to)->toBeNull()
        ->and($done['tasks'][0]->products()->pluck('products.id')->all())->toEqualCanonicalizing([$a->id, $b->id]);

    // Again: already on a task, nothing added, the same count.
    $again = app(StockTakeSchedules::class)->countNow($ctx['store'], $ctx['admin'], $ids, 'Stock with no record');
    expect($again['products_added'])->toBe(0)
        ->and($again['stock_take']->id)->toBe($st->id)
        ->and(StockTake::count())->toBe(1);
});

test('the statement offers "Count these products" to a manager, and "Turn on Stock Take" where it is off', function () {
    $ctx = stockTakeContext();
    stProduct($ctx, 'Unrecorded A', 5);

    test()->actingAs($ctx['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);
    setPermissionsTeamId($ctx['vendor']->id);
    ActiveStore::set($ctx['vendor'], $ctx['owner'], $ctx['store']->id);

    $page = Livewire::test(MonthlyStatement::class)
        ->assertSee('Count these products')
        ->call('countUnexplained')
        ->assertNotified();

    expect(StockTakeTask::whereNull('assigned_to')->count())->toBe(1);

    $ctx['vendor']->update(['stock_take_enabled' => false]);
    Filament::setTenant($ctx['vendor']->fresh());

    Livewire::test(MonthlyStatement::class)
        ->assertDontSee('Count these products')
        ->assertSee('Turn on Stock Take to count from here.');
});

// ── The pack's ceiling ──────────────────────────────────────────────────────

test('the counting phone\'s "is that right?" limit no longer follows the stock', function () {
    expect(\App\Services\StockTake\StockTakePack::ceiling([]))->toBe(100)
        ->and(\App\Services\StockTake\StockTakePack::ceiling([[1, 'Crate', 24], [2, 'Piece', 1]]))->toBe(500);
});

// ── WhatsApp reminders ──────────────────────────────────────────────────────

test('behind at the end of the day: staff active at the branch today are reminded, once', function () {
    $ctx = stockTakeContext();
    fbPhones($ctx);
    $products = collect(range(1, 4))->map(fn ($i) => stProduct($ctx, "Item {$i}", 3)->id);

    Carbon::setTestNow('2026-12-19 08:00:00');   // 09:00 Lagos
    app(StockTakeSchedules::class)->countNow($ctx['store'], $ctx['admin'], $products, 'Weekly', 2);

    // Before 17:00 Lagos nobody is "behind" yet.
    Carbon::setTestNow('2026-12-19 14:30:00');
    app(StockTakeMessages::class)->run();
    expect(fbMessages(StockTakeMessages::BEHIND))->toHaveCount(0);

    // keeperA was in today; keeperB was not.
    DB::table('store_user')->where('user_id', $ctx['keeperA']->id)->update(['last_active_at' => now()]);

    Carbon::setTestNow('2026-12-19 17:30:00');   // 18:30 Lagos
    app(StockTakeMessages::class)->run();
    app(StockTakeMessages::class)->run();

    $sent = fbMessages(StockTakeMessages::BEHIND);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to_number)->toBe('2348030000002')
        ->and($sent[0]->body)->toContain('0 of 2 products counted today')
        ->and($sent[0]->body)->toContain('/stock-take/'.$ctx['vendor']->slug)
        ->and(DeliveryMessage::laneFor($sent[0]->template_key))->toBe(3);
});

test('behind, with nobody active today: every staff contact at the branch, never the owner', function () {
    $ctx = stockTakeContext();
    fbPhones($ctx);

    Carbon::setTestNow('2026-12-19 08:00:00');
    app(StockTakeSchedules::class)->countNow($ctx['store'], $ctx['admin'], [stProduct($ctx, 'Item', 3)->id], 'Weekly', 3);

    Carbon::setTestNow('2026-12-19 17:30:00');
    app(StockTakeMessages::class)->run();

    expect(fbMessages(StockTakeMessages::BEHIND)->pluck('to_number')->all())
        ->toEqualCanonicalizing(['2348030000001', '2348030000002', '2348030000003']);
});

test('overdue goes to approvers (owner and managers), not to counters', function () {
    $ctx = stockTakeContext();
    fbPhones($ctx);

    Carbon::setTestNow('2026-12-17 08:00:00');
    app(StockTakeSchedules::class)->countNow($ctx['store'], $ctx['admin'], [stProduct($ctx, 'Item', 3)->id], 'Weekly', 1);

    Carbon::setTestNow('2026-12-19 09:00:00');   // 10:00 Lagos, two days late
    app(StockTakeMessages::class)->run();

    $sent = fbMessages(StockTakeMessages::OVERDUE);
    expect($sent->pluck('to_number')->all())->toEqualCanonicalizing(['2348039999999', '2348030000001'])
        ->and($sent[0]->body)->toContain('overdue')
        ->and($sent[0]->body)->toContain('/manage/');
});

test('results waiting go to approvers once, and again after three days if still waiting', function () {
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct(['stock_take' => ['end_date' => '2027-01-31']]);
    fbPhones($ctx);

    Carbon::setTestNow('2026-12-19 09:00:00');
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$aisle, $milk, 48]]);
    app(StockTakeMessages::class)->run();
    expect(fbMessages(StockTakeMessages::RESULTS_WAITING))->toHaveCount(2);   // owner + manager

    Carbon::setTestNow('2026-12-20 09:00:00');
    app(StockTakeMessages::class)->run();
    expect(fbMessages(StockTakeMessages::RESULTS_WAITING))->toHaveCount(2);   // nothing new, not yet 3 days

    Carbon::setTestNow('2026-12-22 10:00:00');
    app(StockTakeMessages::class)->run();
    expect(fbMessages(StockTakeMessages::RESULTS_WAITING))->toHaveCount(4);   // three days on, still waiting

    $last = fbMessages(StockTakeMessages::RESULTS_WAITING)->last();
    expect($last->body)->toContain('1 count(s) are waiting')
        ->and($last->body)->not->toContain('₦');
});

test('the shop\'s daily ceiling caps Stock Take messages across every type', function () {
    $ctx = stockTakeContext();
    fbPhones($ctx);
    $ctx['vendor']->update(['stock_take_whatsapp_daily_limit' => 2]);

    Carbon::setTestNow('2026-12-19 08:00:00');
    app(StockTakeSchedules::class)->countNow($ctx['store'], $ctx['admin'], [stProduct($ctx, 'Item', 3)->id], 'Weekly', 3);

    Carbon::setTestNow('2026-12-19 17:30:00');
    app(StockTakeMessages::class)->run();

    expect(fbMessages(StockTakeMessages::BEHIND))->toHaveCount(2)
        ->and(DB::table('stock_take_reminders')->where('type', 'behind')->value('note'))->toContain('daily limit');
});

test('a second counting-code lock-out in a day tells the owner, once', function () {
    $ctx = stockTakeContext();
    fbPhones($ctx);
    $codes = app(StockTakeCodes::class);
    $code = $codes->give($ctx['admin'], $ctx['vendor'], $ctx['keeperA']);
    $who = 's'.$ctx['keeperA']->id;

    $lockOut = function () use ($codes, $ctx, $who, $code) {
        foreach (range(1, StockTakeCodes::MAX_ATTEMPTS) as $i) {
            try {
                $codes->attempt($ctx['store'], $who, $code === '000000' ? '111111' : '000000');
            } catch (ValidationException) {
            }
        }
    };

    Carbon::setTestNow('2026-12-19 09:00:00');
    $lockOut();
    expect(fbMessages(StockTakeMessages::LOCKOUT))->toHaveCount(0);

    Carbon::setTestNow('2026-12-19 09:10:00');
    $lockOut();
    Carbon::setTestNow('2026-12-19 09:20:00');
    $lockOut();

    $sent = fbMessages(StockTakeMessages::LOCKOUT);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to_number)->toBe('2348039999999')
        ->and($sent[0]->body)->toContain($ctx['keeperA']->name)
        ->and(DeliveryMessage::laneFor($sent[0]->template_key))->toBe(2);
});

// ── Approved adjustments in the daily summary ───────────────────────────────

test('the daily summary carries a line for the day\'s approved adjustments, even in a template without the slot', function () {
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct();
    fbPhones($ctx);
    MessageTemplateSeeder::forVendor($ctx['vendor']);
    VendorNotificationSetting::forVendor($ctx['vendor'])->update(['notify_daily_summary' => true]);

    Carbon::setTestNow('2026-12-18 10:00:00');
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$aisle, $milk, 48]]);
    stApprover()->approve($ctx['admin'], stResultFor($task, $milk));

    // A template reworded before Phase 5b: no {{stock_adjustments}} in it.
    MessageTemplate::where('vendor_id', $ctx['vendor']->id)->where('key', DailySummaryNotifier::TEMPLATE_KEY)
        ->update(['body' => "Summary {{summary_date}}\n\n— GadgetPlug"]);

    Carbon::setTestNow('2026-12-19 08:00:00');
    $message = app(DailySummaryNotifier::class)->send($ctx['vendor']->fresh(), Carbon::parse('2026-12-18'));

    expect($message)->not->toBeNull()
        ->and($message->body)->toContain('*Stock counts*')
        ->and($message->body)->toContain('1 stock count adjustment(s) approved, net shortfall ₦2,000.00.')
        ->and($message->body)->toContain('/approved-adjustments')
        ->and(strpos($message->body, 'Stock counts'))->toBeLessThan(strpos($message->body, '— GadgetPlug'));

    // The summary carried it: no message of its own.
    app(StockTakeMessages::class)->run();
    expect(fbMessages(StockTakeMessages::ADJUSTMENTS))->toHaveCount(0);
});

test('with the daily summary off, the owner gets the approved adjustments on their own, once', function () {
    [$ctx, $milk, $aisle, $st, $task] = stOneProduct();
    fbPhones($ctx);
    VendorNotificationSetting::forVendor($ctx['vendor'])->update(['notify_daily_summary' => false]);

    Carbon::setTestNow('2026-12-18 10:00:00');
    stCountAndHandIn($ctx, $task, $ctx['keeperA'], [[$aisle, $milk, 48]]);
    stApprover()->approve($ctx['admin'], stResultFor($task, $milk));

    Carbon::setTestNow('2026-12-19 09:00:00');
    app(StockTakeMessages::class)->run();
    app(StockTakeMessages::class)->run();

    $sent = fbMessages(StockTakeMessages::ADJUSTMENTS);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to_number)->toBe('2348039999999')
        ->and($sent[0]->body)->toContain('Stock counts — Fri 18 Dec 2026')
        ->and($sent[0]->body)->toContain('net shortfall ₦2,000.00');
});

test('in the December summary layout the stock counts line goes right after the procurement block', function () {
    $body = DailySummaryNotifier::withAdjustmentsSlot(MessageTemplateSeeder::DAILY_SUMMARY_BODY);

    expect($body)->toContain('{{procurement_block}}{{stock_adjustments}}')
        ->and(substr_count($body, '{{stock_adjustments}}'))->toBe(1);
});

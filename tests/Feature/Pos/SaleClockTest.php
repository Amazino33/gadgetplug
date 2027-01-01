<?php

use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Services\Reporting\SalesReportService;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// The server's clock is the one a sale is filed by. A till stamps its own
// sales, corrected by the gap it last measured against the server, so these
// pin down the server's half: the header the till measures against, an instant
// stored as the instant it names, and the shop's day used wherever days are
// counted.

function saleClockPayload(array $ctx, string $completedAt, array $overrides = []): array
{
    return array_merge([
        'offline_id' => 'clock-'.uniqid(),
        'items' => [[
            'product_id' => $ctx['product']->id,
            'product_name' => 'Credit Widget',
            'unit_price' => 10000.0,
            'quantity' => 1,
            'discount_amount' => 0,
            'total' => 10000.0,
        ]],
        'discount_amount' => 0,
        'vat_rate' => 0,
        'subtotal' => 10000.0,
        'vat_amount' => 0,
        'total' => 10000.0,
        'payment_method' => 'cash',
        'amount_tendered' => 10000.0,
        'change_given' => 0,
        'completed_at' => $completedAt,
    ], $overrides);
}

function syncOneSale($test, array $ctx, array $payload): PosSale
{
    $test->postJson('/api/pos/sync', [
        'vendor_id' => $ctx['vendor']->id,
        'sales' => [$payload],
    ])->assertSuccessful();

    return PosSale::latest('id')->firstOrFail();
}

test('every POS response carries the server clock for the till to measure against', function () {
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $before = (int) floor(microtime(true) * 1000);

    $response = $this->getJson('/api/pos/sessions/active?vendor_id='.$ctx['vendor']->id);

    $stamp = (int) $response->headers->get('X-Server-Time');

    expect($stamp)->toBeGreaterThanOrEqual($before)
        ->and($stamp)->toBeLessThanOrEqual((int) ceil(microtime(true) * 1000));
});

test('a time sent with an offset is stored as the instant it names, not its wall clock', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00', 'UTC'));
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    // 10:00 in Lagos is 09:00 UTC. Eloquent alone would have kept "10:00".
    $sale = syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-23T10:00:00+01:00'));

    expect($sale->completed_at->utc()->toDateTimeString())->toBe('2026-10-23 09:00:00');
});

test('a sale stamped in the future by a fast till clock is held to when it arrived', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00', 'UTC'));
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $sale = syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-23T13:00:00Z', [
        'device_recorded_at' => '2026-10-23T13:00:00Z',
    ]));

    expect($sale->completed_at->utc()->toDateTimeString())->toBe('2026-10-23 12:00:00')
        // What the till actually said is kept, so the fast clock can be traced.
        ->and($sale->client_recorded_at->utc()->toDateTimeString())->toBe('2026-10-23 13:00:00');
});

test('the till\'s uncorrected clock is kept beside the corrected sale time', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00', 'UTC'));
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    // A PC set an hour slow: corrected by the till to 11:30, its own clock said 10:30.
    $sale = syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-23T11:30:00.000Z', [
        'device_recorded_at' => '2026-10-23T10:30:00.000Z',
    ]));

    expect($sale->completed_at->utc()->toDateTimeString())->toBe('2026-10-23 11:30:00')
        ->and($sale->client_recorded_at->utc()->toDateTimeString())->toBe('2026-10-23 10:30:00');

    // An older till sends no device time; the time it did send stands in.
    $older = syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-23T11:00:00.000Z'));

    expect($older->client_recorded_at->utc()->toDateTimeString())->toBe('2026-10-23 11:00:00');
});

test('a sale rung just after midnight in Lagos is charted on that day, not the UTC day before', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00', 'UTC'));
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    // 23:30 UTC on the 22nd is 00:30 on the 23rd in Lagos.
    syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-22T23:30:00Z'));

    [$from] = BusinessDate::boundsFor('2026-10-22');
    [, $to] = BusinessDate::boundsFor('2026-10-23');

    $series = app(SalesReportService::class)->dailySeries($ctx['vendor']->id, $from, $to);

    expect($series['labels'])->toBe(['22 Oct', '23 Oct'])
        ->and($series['revenue'])->toBe([0.0, 10000.0]);
});

test('the sale time audit lists sales far from when they arrived and changes nothing', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00', 'UTC'));
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $onTime = syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-23T11:59:00Z'));
    $slow = syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-23T11:00:00Z'));

    $this->artisan('pos:audit-sale-times', ['--details' => true])
        ->expectsOutputToContain($slow->reference)
        ->doesntExpectOutputToContain($onTime->reference)
        ->expectsOutputToContain('1 sale(s) in 1 group(s). Nothing has been changed.')
        ->assertSuccessful();

    expect($slow->fresh()->completed_at->utc()->toDateTimeString())->toBe('2026-10-23 11:00:00');
});

/**
 * One sale from a till 8 hours fast, as an old till recorded it before the
 * server started holding future stamps: a credit sale rung at 18:00 in Lagos,
 * stamped 02:00 the next day, its debt filed under that next day too.
 */
function fastClockCreditSale($test, array $ctx): PosSale
{
    $sale = syncOneSale($test, $ctx, saleClockPayload($ctx, '2026-10-23T17:00:00Z', [
        'customer_id' => $ctx['customer']->id,
        'payment_method' => 'debt',
        'amount_tendered' => 0,
    ]));

    DB::table('pos_sales')->where('id', $sale->id)->update(['completed_at' => '2026-10-24 01:00:00']);
    DB::table('pos_customer_ledger_entries')->where('source_id', $sale->id)->update(['occurred_at' => '2026-10-24']);

    return $sale;
}

test('the fix moves a sale from a fast till to when it arrived, and its debt to that day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 17:00:00', 'UTC'));
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $fast = fastClockCreditSale($this, $ctx);
    // Rung offline an hour before it arrived. Its time may well be right, so
    // the fix leaves it alone.
    $offline = syncOneSale($this, $ctx, saleClockPayload($ctx, '2026-10-23T16:00:00Z'));

    $before = File::glob(storage_path('app/backups/sale-times-*.sql'));

    $this->artisan('pos:audit-sale-times', ['--fix' => true])
        ->expectsConfirmation('Take a full database backup first. Correct these sales now?', 'yes')
        ->expectsOutputToContain('1 sale(s) and 1 credit charge(s) corrected.')
        ->assertSuccessful();

    expect($fast->fresh()->completed_at->utc()->toDateTimeString())->toBe('2026-10-23 17:00:00')
        ->and(PosCustomerLedgerEntry::where('source_id', $fast->id)->firstOrFail()->occurred_at->toDateString())->toBe('2026-10-23')
        ->and($offline->fresh()->completed_at->utc()->toDateTimeString())->toBe('2026-10-23 16:00:00');

    // Everything changed is written down first, so it can be put back.
    $written = array_values(array_diff(File::glob(storage_path('app/backups/sale-times-*.sql')), $before));

    expect($written)->toHaveCount(1);

    $restore = File::get($written[0]);
    File::delete($written);

    expect($restore)->toContain("UPDATE pos_sales SET completed_at = '2026-10-24 01:00:00' WHERE id = {$fast->id};")
        ->and($restore)->toContain("SET occurred_at = '2026-10-24")
        ->and($restore)->not->toContain("WHERE id = {$offline->id};");
});

test('declining the fix changes nothing', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 17:00:00', 'UTC'));
    $ctx = debtTenderContext();
    Sanctum::actingAs($ctx['owner']);

    $fast = fastClockCreditSale($this, $ctx);

    $before = File::glob(storage_path('app/backups/sale-times-*.sql'));

    $this->artisan('pos:audit-sale-times', ['--fix' => true])
        ->expectsConfirmation('Take a full database backup first. Correct these sales now?', 'no')
        ->expectsOutputToContain('Nothing has been changed.')
        ->assertSuccessful();

    expect($fast->fresh()->completed_at->utc()->toDateTimeString())->toBe('2026-10-24 01:00:00')
        ->and(File::glob(storage_path('app/backups/sale-times-*.sql')))->toBe($before);
});

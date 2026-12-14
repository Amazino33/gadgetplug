<?php

// Phase 2 of the monthly store statement: the Account Close period is made of
// Lagos trading days, so a sale at 00:30 in Lagos lands on the day it was rung.

use App\Filament\Vendor\Pages\AccountClose;
use App\Models\StoreAccountClose;
use App\Support\Pos\BusinessDate;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/CloseHelpers.php';

uses(RefreshDatabase::class);

function p2ClosePage(array $ctx): \Livewire\Features\SupportTesting\Testable
{
    cashRoles($ctx['vendor']);
    test()->actingAs($ctx['owner']);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($ctx['vendor']);

    return Livewire::test(AccountClose::class)->set('filters', [
        'store_id' => $ctx['store']->id,
        'from' => '2026-11-01',
        'to' => '2026-11-30',
    ]);
}

test('a November close runs from Lagos midnight to Lagos midnight', function () {
    $ctx = closeContext();

    $period = p2ClosePage($ctx)->instance()->period();

    expect($period['from']->copy()->utc()->toDateTimeString())->toBe('2026-10-31 23:00:00')
        ->and($period['to']->copy()->utc()->toDateTimeString())->toBe('2026-11-30 22:59:59');
});

test('a sale at 00:30 in Lagos counts on the Lagos day it was rung', function () {
    $ctx = closeContext();

    // 00:30 on 1 November in Lagos: inside November.
    closeSale($ctx, 'cash', 10000, ['completed_at' => Carbon::parse('2026-10-31 23:30:00', 'UTC')]);
    // 00:30 on 1 December in Lagos: outside it, though it is still 30 Nov in UTC.
    closeSale($ctx, 'cash', 7000, ['completed_at' => Carbon::parse('2026-11-30 23:30:00', 'UTC')]);

    $balance = p2ClosePage($ctx)->instance()->balance();

    expect((float) $balance['balance']['value_sold'])->toBe(10000.0);
});

test('period dates print as the Lagos days that were chosen, old and new closes alike', function () {
    // New: Lagos bounds stored in UTC.
    expect(BusinessDate::periodStartDate(Carbon::parse('2026-10-31 23:00:00', 'UTC'), 'd M Y'))->toBe('01 Nov 2026')
        ->and(BusinessDate::periodEndDate(Carbon::parse('2026-11-30 22:59:59', 'UTC'), 'd M Y'))->toBe('30 Nov 2026')
        // Old: UTC-day bounds, as Account Close stored them before this fix.
        ->and(BusinessDate::periodStartDate(Carbon::parse('2026-11-01 00:00:00', 'UTC'), 'd M Y'))->toBe('01 Nov 2026')
        ->and(BusinessDate::periodEndDate(Carbon::parse('2026-11-30 23:59:59', 'UTC'), 'd M Y'))->toBe('30 Nov 2026');
});

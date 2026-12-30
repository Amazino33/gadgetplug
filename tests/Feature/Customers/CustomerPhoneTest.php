<?php

use App\Models\PosCustomer;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Customers\CustomerPhoneBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function phoneVendor(string $name = 'Phone Shop'): Vendor
{
    return Vendor::create(['user_id' => User::factory()->create()->id, 'name' => $name]);
}

it('writes every Nigerian form of a number the same way', function (string $typed) {
    expect(PosCustomer::normalisePhone($typed))->toBe('08031234567');
})->with([
    '+2348031234567',
    '2348031234567',
    '08031234567',
    '0803 123 4567',
    '+234 (803) 123-4567',
    '8031234567',
]);

it('keeps a foreign number as +digits, and blank as null', function () {
    expect(PosCustomer::normalisePhone('+44 7700 900123'))->toBe('+447700900123')
        ->and(PosCustomer::normalisePhone('   '))->toBeNull()
        ->and(PosCustomer::normalisePhone(null))->toBeNull();
});

it('says why a number cannot be saved', function () {
    expect(PosCustomer::phoneProblem('0803123'))->not->toBeNull()
        ->and(PosCustomer::phoneProblem('n/a'))->not->toBeNull()
        ->and(PosCustomer::phoneProblem('+2348031234567'))->toBeNull()
        ->and(PosCustomer::phoneProblem('+447700900123'))->toBeNull()
        ->and(PosCustomer::phoneProblem(null))->toBeNull();
});

it('normalises on every save and finds a customer however the number is typed', function () {
    $vendor = phoneVendor();
    $customer = PosCustomer::create(['vendor_id' => $vendor->id, 'name' => 'Ada', 'phone' => '+234 803 123 4567']);

    expect($customer->fresh()->phone)->toBe('08031234567')
        ->and(PosCustomer::findByPhone($vendor->id, '2348031234567')?->id)->toBe($customer->id)
        ->and(PosCustomer::findByPhone(phoneVendor('Other')->id, '08031234567'))->toBeNull();
});

it('backfills phones, reports duplicates without merging them, and holds back the unique index', function () {
    $vendor = phoneVendor();
    $other  = phoneVendor('Other');

    // As on a live database before this ran: no unique index yet.
    Schema::table('pos_customers', fn ($t) => $t->dropUnique(CustomerPhoneBackfill::UNIQUE_INDEX));

    // Written straight to the table, as older code did, bypassing the model.
    DB::table('pos_customers')->insert([
        ['vendor_id' => $vendor->id, 'name' => 'Ada',     'phone' => '+2348031234567', 'created_at' => now(), 'updated_at' => now()],
        ['vendor_id' => $vendor->id, 'name' => 'Ada Obi', 'phone' => '0803 123 4567',  'created_at' => now(), 'updated_at' => now()],
        ['vendor_id' => $vendor->id, 'name' => 'Bola',    'phone' => '2348059876543',  'created_at' => now(), 'updated_at' => now()],
        ['vendor_id' => $vendor->id, 'name' => 'Blank',   'phone' => '',               'created_at' => now(), 'updated_at' => now()],
        ['vendor_id' => $vendor->id, 'name' => 'Odd',     'phone' => '12345',          'created_at' => now(), 'updated_at' => now()],
        // The same number at another shop is a different customer, not a clash.
        ['vendor_id' => $other->id,  'name' => 'Ada',     'phone' => '08031234567',    'created_at' => now(), 'updated_at' => now()],
    ]);

    $report = app(CustomerPhoneBackfill::class)->apply();

    expect($report['duplicates'])->toHaveCount(1)
        ->and($report['duplicates'][0]['phone'])->toBe('08031234567')
        ->and($report['duplicates'][0]['customers']->pluck('name')->all())->toBe(['Ada', 'Ada Obi'])
        ->and($report['unreadable']->pluck('name')->all())->toBe(['Odd'])
        ->and($report['indexed'])->toBeFalse();

    // Both clashing records are untouched; nothing was merged.
    expect(DB::table('pos_customers')->where('vendor_id', $vendor->id)->count())->toBe(5)
        ->and(DB::table('pos_customers')->where('name', 'Ada Obi')->value('phone'))->toBe('0803 123 4567')
        ->and(DB::table('pos_customers')->where('name', 'Bola')->value('phone'))->toBe('08059876543')
        ->and(DB::table('pos_customers')->where('name', 'Blank')->value('phone'))->toBeNull()
        ->and(Schema::hasIndex('pos_customers', CustomerPhoneBackfill::UNIQUE_INDEX))->toBeFalse();
});

it('adds the unique index once nothing clashes', function () {
    $vendor = phoneVendor();
    // RefreshDatabase already ran the migration on an empty table, so the
    // index exists; take it away to see --fix put it back.
    Schema::table('pos_customers', fn ($t) => $t->dropUnique(CustomerPhoneBackfill::UNIQUE_INDEX));

    DB::table('pos_customers')->insert([
        'vendor_id' => $vendor->id, 'name' => 'Ada', 'phone' => '+2348031234567', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('customers:phones', ['--fix' => true])->assertSuccessful();

    expect(Schema::hasIndex('pos_customers', CustomerPhoneBackfill::UNIQUE_INDEX))->toBeTrue()
        ->and(DB::table('pos_customers')->value('phone'))->toBe('08031234567');

    expect(fn () => DB::table('pos_customers')->insert([
        'vendor_id' => $vendor->id, 'name' => 'Copy', 'phone' => '08031234567', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(\Illuminate\Database\UniqueConstraintViolationException::class);
});

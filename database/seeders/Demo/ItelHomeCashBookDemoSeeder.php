<?php

namespace Database\Seeders\Demo;

use App\Actions\Cash\RecordPastHandoverAction;
use App\Actions\Cash\ResolveCashSubmissionAction;
use App\Models\CashSubmission;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * LOCAL DEMO ONLY. Copies the first week of November in from Itel Home's paper
 * cash book (the days before its first live handover on 7 Nov), as staff would
 * with "Copy from the cash book", and has the owner confirm some of them.
 *
 * Needs ItelHomeNovemberDemoSeeder first. Refuses on production and if the
 * book has already been copied in.
 *
 *   php artisan db:seed --class="Database\Seeders\Demo\ItelHomeCashBookDemoSeeder"
 */
class ItelHomeCashBookDemoSeeder extends \Illuminate\Database\Seeder
{
    /** Day => [amount, confirmed by the owner?]. Copied blind: none matches the system exactly. */
    private const BOOK = [
        '2026-11-02' => [180000, true],
        '2026-11-03' => [240000, true],
        '2026-11-04' => [95000, true],
        '2026-11-05' => [310000, false],
        '2026-11-06' => [150000, false],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo data is never seeded on production.');
        }

        $vendor = Vendor::where('name', ItelHomeNovemberDemoSeeder::VENDOR_NAME)->first();
        $store = $vendor ? Store::where('vendor_id', $vendor->id)->where('name', 'Itel Home')->first() : null;

        if (! $store) {
            $this->command?->warn('Run ItelHomeNovemberDemoSeeder first.');

            return;
        }

        if (CashSubmission::where('store_id', $store->id)->backfilled()->exists()) {
            $this->command?->warn('The cash book is already copied in; nothing seeded.');

            return;
        }

        $owner = User::findOrFail($vendor->user_id);
        $cashier = User::where('name', 'Blessing (demo)')->whereHas('stores', fn ($q) => $q->where('stores.id', $store->id))->firstOrFail();

        DB::transaction(function () use ($owner, $cashier, $store) {
            foreach (self::BOOK as $date => [$amount, $confirm]) {
                $row = app(RecordPastHandoverAction::class)->execute(
                    recorder: $owner,
                    store: $store,
                    handedBy: $cashier,
                    date: $date,
                    amount: $amount,
                    handedTo: $owner,
                    note: 'Cash book p.'.(int) substr($date, -2),
                );

                if ($confirm) {
                    app(ResolveCashSubmissionAction::class)->confirm($row, $owner);
                }
            }
        });
    }
}

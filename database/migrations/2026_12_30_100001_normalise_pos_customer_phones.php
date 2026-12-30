<?php

use App\Services\Customers\CustomerPhoneBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Every customer phone into one form, then one customer per number per shop.
 *
 * Does NOT fail when two customers turn out to share a number. deploy.sh runs
 * migrations after pulling the new code, so a throw here would leave that code
 * running on a half-migrated database. The clashes are reported instead, the
 * unique index is held back, and `php artisan customers:phones --fix` adds it
 * once the shop has dealt with them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(CustomerPhoneBackfill::class)->apply();

        if ($report['duplicates']->isEmpty()) {
            return;
        }

        $message = sprintf(
            '%d phone number(s) are shared by more than one customer, so the one-customer-per-number index was not added. '
            .'Run `php artisan customers:phones` to list them, resolve them, then `php artisan customers:phones --fix`.',
            $report['duplicates']->count(),
        );

        Log::warning($message, ['duplicates' => $report['duplicates']->toArray()]);

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            fwrite(STDOUT, "\n  WARNING: {$message}\n\n");
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('pos_customers', CustomerPhoneBackfill::UNIQUE_INDEX)) {
            Schema::table('pos_customers', function (Blueprint $table) {
                $table->index(['vendor_id', 'phone']);
                $table->dropUnique(CustomerPhoneBackfill::UNIQUE_INDEX);
            });
        }
    }
};

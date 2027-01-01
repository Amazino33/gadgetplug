<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Automatic stock counts (statement Phase 5a).
//
//   stock_take_schedules       per branch, any number: what to count (scope),
//                              how often, how many days staff get, and whether
//                              the dearest products come first. Settings, not
//                              code; paused, edited or deleted by a manager.
//   stock_take_schedule_runs   one row per schedule per day it ran: the run is
//                              idempotent (unique schedule + day), and the row
//                              says what it added to which stock take, and
//                              whether it was a catch-up for a missed day.
//   stock_takes.scope_product_ids  a stock take fed only by product-list
//                              schedules counts those products, not the whole
//                              branch (null: the whole branch, as before).
//   stock_takes.schedule_id    opened by a schedule: closes itself once every
//                              task is in and every result decided.
//   stock_take_tasks.assigned_to   nullable: a task for the branch, picked up
//                              (claimed) by whoever opens it first.
//   stock_take_tasks.schedule_id / order_by_value   which schedule made it, and
//                              "dearest first" for its list.
//   stores.stock_take_join_key a QR per branch; rotating it retires only that
//                              branch's printed QR.
//   vendors.stock_take_shop_qr_retired_at   the old shop-wide QR keeps working
//                              until the owner retires it; then it never opens.
//   stock_take_codes           6-digit counting codes (hashed) for staff who
//                              count, kept apart from counters' codes because
//                              staff keep their panel; a code session opens
//                              only the Stock Take app.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_take_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // everything | products | aisles | categories
            $table->string('scope', 16);
            $table->json('scope_ids')->nullable();
            // daily | weekly | monthly | every_n_days
            $table->string('frequency', 16);
            $table->unsignedTinyInteger('weekday')->nullable();      // 1 = Monday … 7 = Sunday
            $table->unsignedTinyInteger('month_day')->nullable();    // 1–31; past the month's end means its last day
            $table->unsignedSmallInteger('interval_days')->nullable();
            $table->date('starts_on');
            $table->unsignedSmallInteger('window_days');
            $table->boolean('high_value_first')->default(false);
            // Products per task: smaller tasks let more people count at once.
            $table->unsignedSmallInteger('task_size')->default(25);
            $table->boolean('is_paused')->default(false);
            // Set when it is edited or turned back on: no catch-up for an
            // occurrence before this (paused, or under the old settings).
            $table->date('counts_from')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['store_id', 'is_paused']);
        });

        Schema::create('stock_take_schedule_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_take_schedule_id')->constrained()->cascadeOnDelete();
            $table->date('run_on');
            $table->foreignId('stock_take_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('products_added')->default(0);
            $table->unsignedInteger('tasks_created')->default(0);
            // Run late for a missed day (the scheduler was down): once, for
            // the most recent missed occurrence; run_on is that day.
            $table->boolean('is_catch_up')->default(false);
            $table->string('note', 200)->nullable();
            $table->timestamps();

            $table->unique(['stock_take_schedule_id', 'run_on'], 'stsr_schedule_day_unique');
        });

        Schema::table('stock_takes', function (Blueprint $table) {
            $table->json('scope_product_ids')->nullable()->after('carried_product_ids');
            $table->foreignId('schedule_id')->nullable()->after('scope_product_ids')
                ->constrained('stock_take_schedules')->nullOnDelete();
        });

        Schema::table('stock_take_tasks', function (Blueprint $table) {
            $table->foreignId('assigned_to')->nullable()->change();
            $table->foreignId('schedule_id')->nullable()->after('parent_task_id')
                ->constrained('stock_take_schedules')->nullOnDelete();
            $table->boolean('order_by_value')->default(false)->after('schedule_id');
            $table->index(['store_id', 'assigned_to', 'status'], 'stt_store_unclaimed_idx');
        });

        Schema::table('stores', function (Blueprint $table) {
            $table->string('stock_take_join_key', 40)->nullable()->unique();
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->timestamp('stock_take_shop_qr_retired_at')->nullable();
        });

        Schema::create('stock_take_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash');
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_signed_in_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['vendor_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_take_codes');

        Schema::table('vendors', fn (Blueprint $table) => $table->dropColumn('stock_take_shop_qr_retired_at'));

        Schema::table('stores', function (Blueprint $table) {
            $table->dropUnique(['stock_take_join_key']);
            $table->dropColumn('stock_take_join_key');
        });

        Schema::table('stock_take_tasks', function (Blueprint $table) {
            // MySQL leans on this index for the store_id foreign key, so the key
            // gets one of its own before it goes.
            $table->index('store_id', 'stock_take_tasks_store_id_foreign');
            $table->dropIndex('stt_store_unclaimed_idx');
            $table->dropConstrainedForeignId('schedule_id');
            $table->dropColumn('order_by_value');
        });

        Schema::table('stock_takes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('schedule_id');
            $table->dropColumn('scope_product_ids');
        });

        Schema::dropIfExists('stock_take_schedule_runs');
        Schema::dropIfExists('stock_take_schedules');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Phase 5b: who decides on counts, and the WhatsApp reminders that keep them moving.
//
//   stock_take_results.decided_own_count   the decision was made by someone who counted it
//                                          (only the owner may, with a note): "approved own
//                                          count" in the history, a red flag on the statement
//   stock_take_results.unexplained_qty     stock with no movement record behind it, as it was
//                                          when an approved count confirmed the shelf. Data
//                                          health leaves the product out while it is unchanged.
//   vendors.stock_take_owner_above         differences worth more than this (₦) are the
//                                          owner's to decide; null = off (the default)
//   vendors.stock_take_whatsapp_daily_limit  most Stock Take WhatsApp messages a day, per shop
//   stock_take_reminders                   one row per reminder sent: at most one per branch
//                                          (or person, for lock-outs) per type per day
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_take_results', function (Blueprint $table) {
            $table->boolean('decided_own_count')->default(false)->after('override_note');
            $table->decimal('unexplained_qty', 12, 3)->nullable()->after('decided_own_count');
        });

        Schema::table('vendors', function (Blueprint $table) {
            $table->decimal('stock_take_owner_above', 14, 2)->nullable();
            $table->unsignedSmallInteger('stock_take_whatsapp_daily_limit')->default(20);
        });

        Schema::create('stock_take_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('stock_take_id')->nullable()->constrained()->nullOnDelete();
            // behind | overdue | results_waiting | lockout | adjustments
            $table->string('type', 30);
            // Lagos day it was sent for.
            $table->date('sent_on');
            // What the "once a day" is per: "store:5", or "user:7" for a lock-out.
            $table->string('subject', 40);
            $table->unsignedSmallInteger('recipients')->default(0);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['vendor_id', 'type', 'subject', 'sent_on'], 'stock_take_reminders_once_a_day');
            $table->index(['store_id', 'type', 'sent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_take_reminders');

        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn(['stock_take_owner_above', 'stock_take_whatsapp_daily_limit']);
        });

        Schema::table('stock_take_results', function (Blueprint $table) {
            $table->dropColumn(['decided_own_count', 'unexplained_qty']);
        });
    }
};

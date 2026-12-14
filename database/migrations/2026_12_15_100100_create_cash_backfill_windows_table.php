<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Days the owner has opened for copying handovers in from the cash book.
//
// Without one, a past handover can only be recorded for a day before the
// branch's first live handover, so the book cannot be used to write over days
// the system already recorded. The owner opens a window when the book holds a
// day the system missed. It covers from_date..to_date (Lagos days) and stays
// open until open_until, or until the owner closes it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_backfill_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained();
            $table->date('from_date');
            $table->date('to_date');
            $table->timestamp('open_until');
            $table->text('note')->nullable();
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['store_id', 'open_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_backfill_windows');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Handovers copied in from the paper cash book (Phase 3 of the monthly statement).
//
// handed_at   when the cash changed hands. A live handover changed hands when
//             it was recorded, so every existing row gets its created_at. A
//             handover from the book changed hands on the day the book says,
//             which can be weeks before it was typed in; created_at stays the
//             honest "when it was entered".
// source      live (recorded at the moment, the receiver answers for it) or
//             backfill (copied from the book; only the owner answers for it).
// recorded_by who typed a backfill in. The submitter is who the book says
//             handed the cash over, which is often somebody else.
// handed_to_name  the receiver as the book names them, when that person has no
//             account here.
// reviewed_by the owner who confirmed or disputed a backfill. On a live row the
//             receiver is the one who answers and received_by already says so.
// expected_amount becomes nullable: a backfill has no expected figure. The book
//             is copied blind, and the statement compares the days afterwards.
//
// Only adds, and fills handed_at from data already there. Nothing is removed.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_submissions', function (Blueprint $table) {
            $table->timestamp('handed_at')->nullable()->after('status');
            $table->string('source', 20)->default('live')->after('handed_at');
            $table->foreignId('recorded_by')->nullable()->after('source')->constrained('users');
            $table->string('handed_to_name', 120)->nullable()->after('received_by');
            $table->foreignId('reviewed_by')->nullable()->after('confirmed_at')->constrained('users');

            $table->index(['store_id', 'handed_at']);
            $table->index(['store_id', 'source']);
        });

        Schema::table('cash_submissions', function (Blueprint $table) {
            $table->decimal('expected_amount', 12, 2)->nullable()->change();
        });

        DB::table('cash_submissions')
            ->whereNull('handed_at')
            ->update(['handed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('cash_submissions', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'handed_at']);
            $table->dropIndex(['store_id', 'source']);
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['handed_at', 'source', 'handed_to_name']);
        });
    }
};

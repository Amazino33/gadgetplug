<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// How, and by whom, each picker payment was taken.
//
// A part-payment that does not complete a unit is banked against the line and
// only becomes a sale when a later payment finishes the unit — under whoever
// took that later payment and on that later method. Without these two columns
// nobody can say which drawer the earlier money sits in. Filled from now on;
// older rows stay null, because guessing them would be inventing history.
//
// Additive only. The expected-cash treatment of banked money is unchanged here
// (the full fix is with the rest of Pickings, Phase 6).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('picking_ledger_entries', function (Blueprint $table) {
            $table->string('payment_method', 20)->nullable()->after('unit_price');
            $table->foreignId('collected_by')->nullable()->after('payment_method')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('picking_ledger_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('collected_by');
            $table->dropColumn('payment_method');
        });
    }
};

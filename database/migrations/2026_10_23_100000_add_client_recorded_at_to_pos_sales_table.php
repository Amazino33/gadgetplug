<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What the till's own clock said when the sale was rung, before any correction.
//
// completed_at is the till's time corrected against the server's clock, and is
// what every report reads. This is kept beside it only for auditing: a till
// whose clock is wrong shows up as a gap between the two, and the gap says by
// how much. Null on sales rung before tills sent it, and on counter sales the
// server stamps itself.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->timestamp('client_recorded_at')->nullable()->after('completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->dropColumn('client_recorded_at');
        });
    }
};

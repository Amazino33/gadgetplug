<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Whether the till may sell on credit.
//
// On by default: every shop could until now, so nothing changes for anyone
// until they turn it off. Debts already recorded are untouched either way.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->boolean('pos_debt_enabled')->default(true)->after('pos_allow_price_change');
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn('pos_debt_enabled');
        });
    }
};

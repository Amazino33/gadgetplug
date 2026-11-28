<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a stock take opens in the Stock Take app (the default) or on the
 * classic page. A switch per shop, on the Stock Takes screen, so the classic
 * page can be brought back at once if the app ever misbehaves live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->boolean('stock_take_opens_app')->default(true)->after('stock_take_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn('stock_take_opens_app');
        });
    }
};

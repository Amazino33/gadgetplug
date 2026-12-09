<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lets one branch sell below zero while the others refuse, or the other way
// round.
//
// Nullable on purpose: null means "follow the shop's setting", which is what
// every existing branch does after this runs. A product's own override still
// wins over both.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->boolean('allow_negative_stock')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn('allow_negative_stock');
        });
    }
};

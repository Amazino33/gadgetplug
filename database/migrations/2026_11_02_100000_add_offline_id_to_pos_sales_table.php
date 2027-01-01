<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The till's own id for a checkout, kept whole.
 *
 * A replayed checkout used to be recognised by its reference, which is only the
 * first 8 hex characters of md5(offline_id) — about 4.3 billion values, unique
 * across every vendor. Once enough sales exist, a new sale's reference matches
 * an old one by chance and the new sale is taken for a replay and never
 * recorded. The full id, unique per vendor, is what a replay is matched on now;
 * the reference stays as a display label only.
 *
 * Nullable: sales written before this have no full id to recover — md5 cannot
 * be reversed. MySQL and SQLite both allow any number of nulls under a unique
 * index, so the old rows sit under it untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->string('offline_id', 64)->nullable()->after('reference');
            $table->unique(['vendor_id', 'offline_id'], 'pos_sales_vendor_offline_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->dropUnique('pos_sales_vendor_offline_id_unique');
            $table->dropColumn('offline_id');
        });
    }
};

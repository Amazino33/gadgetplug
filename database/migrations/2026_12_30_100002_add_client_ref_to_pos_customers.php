<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A customer added on a till with no signal has no server id yet. The till
// gives them this reference instead, and every sale to them carries it, so
// however many times (or in whatever order) those arrive, they are one person.
//
// Unique within the shop, not across all of them: a reference is only ever
// looked up inside the shop whose till sent it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_customers', function (Blueprint $table) {
            $table->string('client_ref', 64)->nullable()->after('vendor_id');
            $table->unique(['vendor_id', 'client_ref'], 'pos_customers_vendor_client_ref_unique');
        });
    }

    public function down(): void
    {
        Schema::table('pos_customers', function (Blueprint $table) {
            $table->dropUnique('pos_customers_vendor_client_ref_unique');
            $table->dropColumn('client_ref');
        });
    }
};

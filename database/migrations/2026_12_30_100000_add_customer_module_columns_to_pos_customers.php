<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_customers', function (Blueprint $table) {
            // Null means no limit. Enforced from the credit sales phase on.
            $table->decimal('credit_limit', 12, 2)->nullable()->after('notes');

            // Kept equal to the sum of the customer's loyalty transactions by
            // the one service that writes either.
            $table->integer('points_balance')->default(0)->after('credit_limit');

            // Off hides them from the till's search without losing anything.
            $table->boolean('is_active')->default(true)->after('points_balance');

            $table->softDeletes();
        });

        // The read every customer figure is built from: one shop's sales for
        // one customer, by date.
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->index(['vendor_id', 'customer_id', 'completed_at'], 'pos_sales_vendor_customer_completed_index');
        });
    }

    public function down(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->dropIndex('pos_sales_vendor_customer_completed_index');
        });

        Schema::table('pos_customers', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn(['credit_limit', 'points_balance', 'is_active']);
        });
    }
};

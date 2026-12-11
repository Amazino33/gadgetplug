<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// For the Sales & Profit report.
//
// vendors.low_margin_percent — below this margin a product is flagged "Low
// margin". Separate from pos_min_margin_percent, which is the floor a cashier
// may haggle down to at the till and defaults to 0.
//
// product_price_history — every change to a product's cost or selling prices
// from now on: which unit, old → new, who, when, and what made it (a purchase,
// an edit, the bulk price page, an import). Nothing is backfilled: there is
// no record of changes made before this table existed.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->decimal('low_margin_percent', 5, 2)->default(5)->after('pos_min_margin_percent');
        });

        Schema::create('product_price_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // Null for the product's own (base unit) prices and cost.
            $table->foreignId('product_unit_id')->nullable()->constrained()->nullOnDelete();
            // Snapshots, so a renamed or deleted unit does not rewrite history.
            $table->string('unit_name', 64)->nullable();
            $table->unsignedInteger('conversion_factor')->default(1);
            // Cost is per base unit and only changes on the product itself.
            $table->decimal('old_cost', 12, 2)->nullable();
            $table->decimal('new_cost', 12, 2)->nullable();
            $table->decimal('old_price', 12, 2)->nullable();
            $table->decimal('new_price', 12, 2)->nullable();
            $table->decimal('old_wholesale_price', 12, 2)->nullable();
            $table->decimal('new_wholesale_price', 12, 2)->nullable();
            $table->boolean('cost_changed')->default(false);
            $table->boolean('price_changed')->default(false);
            // purchase | edit | change_price | import | other
            $table->string('source', 24)->default('edit');
            $table->string('reference')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('changed_at')->useCurrent();
            $table->timestamps();

            $table->index(['vendor_id', 'changed_at']);
            $table->index(['product_id', 'changed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_price_history');

        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn('low_margin_percent');
        });
    }
};

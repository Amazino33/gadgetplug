<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What each sold line earned, worked out once when the sale is saved, so every
// screen (dashboard, Sales Report, Financial Report, the Sales & Profit report)
// reads the same three figures instead of each doing its own arithmetic.
//
//   net_total   — the line's money after its own discount AND its share of a
//                 whole-cart discount, VAT excluded. The lines of a sale add up
//                 to exactly subtotal − discount_amount, so product totals
//                 match the receipts.
//   line_cost   — what the units really cost: the delivery batches they were
//                 drawn from (cost_total), or, for a line with no batch cost,
//                 unit_cost (per base unit, unchanged) × quantity. NULL when
//                 the cost is not known: shown as "No cost", never as 100%
//                 profit.
//   line_profit — net_total − line_cost; NULL with line_cost.
//   cost_source — where the cost came from: batch or fallback, or for lines
//                 written before this column with no cost of their own,
//                 backfilled_history / backfilled_current (sales:backfill-cost).
//                 NULL means not costed yet.
//
// All nullable: old lines stay as they are until the backfill command fills
// them, and nothing that already reads pos_sale_items changes meaning.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_sale_items', function (Blueprint $table) {
            $table->decimal('net_total', 12, 2)->nullable()->after('total');
            $table->decimal('line_cost', 14, 2)->nullable()->after('net_total');
            $table->decimal('line_profit', 14, 2)->nullable()->after('line_cost');
            $table->string('cost_source', 24)->nullable()->after('line_profit');
        });
    }

    public function down(): void
    {
        Schema::table('pos_sale_items', function (Blueprint $table) {
            $table->dropColumn(['net_total', 'line_cost', 'line_profit', 'cost_source']);
        });
    }
};

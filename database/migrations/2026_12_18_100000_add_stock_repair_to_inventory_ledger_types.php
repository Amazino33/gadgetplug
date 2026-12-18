<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Data-repair commands get their own movement type (statement Phase 5): a
// repair fixes the records, it is not a count, and must never show as
// "found by a count". Older repair rows keep 'audit_correction' (the ledger
// is never edited) and are told apart by reference (App\Support\StockRepairs).
//
// MySQL only: the SQLite test suite has no CHECK on this column.
return new class extends Migration
{
    private const TYPES_AFTER = "'online_sale','pos_sale','restock','audit_correction','refund','reserved','dispatched','reservation_released','pos_void','pos_return','store_transfer','stock_adjustment','picking_out','picking_return','online_return','count_adjustment','stock_repair'";

    private const TYPES_BEFORE = "'online_sale','pos_sale','restock','audit_correction','refund','reserved','dispatched','reservation_released','pos_void','pos_return','store_transfer','stock_adjustment','picking_out','picking_return','online_return','count_adjustment'";

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE inventory_ledgers MODIFY COLUMN transaction_type ENUM('.self::TYPES_AFTER.') NOT NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Back to what the repair commands wrote before.
        DB::table('inventory_ledgers')->where('transaction_type', 'stock_repair')->update(['transaction_type' => 'audit_correction']);

        DB::statement('ALTER TABLE inventory_ledgers MODIFY COLUMN transaction_type ENUM('.self::TYPES_BEFORE.') NOT NULL');
    }
};

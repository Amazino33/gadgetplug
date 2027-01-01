<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The kind of refusal, so the list can say what puts each one right.
//
// And clears false alarms: when a till sent the same sale twice at once, the
// slower copy was logged as refused although the sale was saved. Any row whose
// sale is in the books is marked as got in. It changes no sale, money or stock.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_sync_rejections', function (Blueprint $table) {
            $table->string('code', 32)->nullable()->after('status');
        });

        DB::table('pos_sync_rejections')->whereNull('synced_at')->select(['id', 'vendor_id', 'offline_id'])
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $sale = DB::table('pos_sales')
                        ->where('vendor_id', $row->vendor_id)
                        ->where('reference', 'POS-'.strtoupper(substr(md5($row->offline_id), 0, 8)))
                        ->first(['id', 'created_at']);

                    if ($sale) {
                        DB::table('pos_sync_rejections')->where('id', $row->id)->update([
                            'pos_sale_id' => $sale->id,
                            'synced_at' => $sale->created_at ?? now(),
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('pos_sync_rejections', fn (Blueprint $table) => $table->dropColumn('code'));
    }
};

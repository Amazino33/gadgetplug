<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Offline sales the server turned away.
//
// A till that rings a sale without signal keeps it and sends it later. When the
// server refuses it (rejected) or fails on it (error), the till is told and the
// server forgets — so a sale the goods have already left with can be missing
// from every report with nothing on the server to say so. This keeps a row per
// refused sale, with the till's own copy of it, so somebody can find it and the
// monthly statement can say how many are still missing.
//
// One row per (vendor, offline_id): a till retries, and a hundred retries of one
// sale are still one missing sale. attempts and last_seen_at say how often it
// came back; synced_at / pos_sale_id say it finally got in.
//
// A log, not a ledger: it records what the till said, never money or stock.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sync_rejections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            // Where the till said the sale was rung; null when it did not say,
            // or named a branch that is not this vendor's.
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            // The signed-in user whose till sent it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The till does not send a device id with /sync today; kept for when
            // it does, with the browser and address as the best available hint.
            $table->string('device_id', 64)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('offline_id', 100);
            $table->string('status', 16);
            $table->text('reason')->nullable();
            $table->decimal('total', 12, 2)->nullable();
            $table->timestamp('sale_completed_at')->nullable();
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->foreignId('pos_sale_id')->nullable()->constrained('pos_sales')->nullOnDelete();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['vendor_id', 'offline_id'], 'psr_vendor_offline_unique');
            $table->index(['store_id', 'synced_at'], 'psr_store_synced_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_sync_rejections');
    }
};

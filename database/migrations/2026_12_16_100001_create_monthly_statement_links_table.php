<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every time a finalised statement is sent, one row: who sent it, to which
// number, by which channel, what happened, and the link it carried. The link
// opens only this statement at this branch, expires (14 days) and can be
// revoked. Rows are never deleted; revoking stamps revoked_at.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_statement_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monthly_statement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained();
            $table->char('token', 40)->unique();
            $table->string('channel', 20);
            $table->string('recipient', 40);
            $table->foreignId('sent_by')->constrained('users');
            $table->timestamp('sent_at');
            $table->timestamp('expires_at');
            // sent | failed | link_generated (whatever the channel reported)
            $table->string('send_status', 20)->default('queued');
            $table->foreignId('delivery_message_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('last_opened_at')->nullable();
            $table->timestamps();

            $table->index(['monthly_statement_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_statement_links');
    }
};

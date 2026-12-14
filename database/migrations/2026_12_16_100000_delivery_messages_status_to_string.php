<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// delivery_messages.status stops being an ENUM and becomes a plain string.
//
// It was created as ENUM('queued','sent','failed','link_generated'). The
// WhatsApp brake later added 'held' (wait while sending is paused, go out on
// Resume) and the digest added 'merged' (folded into another message to the
// same number), but the ENUM was never widened. MySQL refused both writes
// ("Data truncated for column 'status'"), so a held message crashed its job
// and ended as 'failed' (never sent, and Resume found nothing to send), and a
// digest rolled back and failed whole. The SQLite test database had lost the
// ENUM's check when the table was rebuilt, so no test saw it.
//
// The same move orders.status and recipient_type made: a schema change that
// widens identically on MySQL and SQLite, with the allowed values kept in code
// (DeliveryMessage::STATUSES). Existing rows keep their values.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_messages', function (Blueprint $table) {
            $table->string('status', 30)->default('queued')->change();
        });
    }

    public function down(): void
    {
        // Stays a string: narrowing back to the ENUM would fail on any row
        // already 'held' or 'merged'.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Finalised monthly statements (Phase 4). Each row is a frozen copy: the whole
// statement payload as it stood, its fingerprint, and who finalised it. Never
// edited; finalising again adds the next version and marks this one replaced.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained();
            $table->string('period_type', 10);
            $table->date('period_from');
            $table->date('period_to');
            $table->string('period_label', 60);
            $table->unsignedInteger('version');
            $table->string('reference', 60)->unique();
            // The payload exactly as frozen; fingerprint = sha256 of this text.
            $table->longText('payload_json');
            $table->char('fingerprint', 64);
            $table->unsignedSmallInteger('builder_version');
            $table->boolean('is_provisional');
            $table->foreignId('finalised_by')->constrained('users');
            // owner | platform_admin
            $table->string('finalised_role', 20);
            $table->timestamp('finalised_at');
            $table->timestamp('replaced_at')->nullable();
            $table->foreignId('replaced_by_id')->nullable()->constrained('monthly_statements')->nullOnDelete();
            $table->timestamps();

            $table->unique(['store_id', 'period_from', 'period_to', 'version'], 'monthly_statements_version_unique');
            $table->index(['vendor_id', 'store_id', 'period_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_statements');
    }
};

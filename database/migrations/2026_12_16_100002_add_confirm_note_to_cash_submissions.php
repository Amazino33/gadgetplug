<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The owner may say something when confirming a cash-book line (optional).
// It goes on the statement next to the line, and onto the frozen copy.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_submissions', function (Blueprint $table) {
            $table->text('confirm_note')->nullable()->after('dispute_note');
        });
    }

    public function down(): void
    {
        Schema::table('cash_submissions', function (Blueprint $table) {
            $table->dropColumn('confirm_note');
        });
    }
};

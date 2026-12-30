<?php

use App\Services\Customers\UnknownCustomerDebts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// Credit sales that reached the server without saying who owes for them.
//
// Not a row on the customer ledger: that says a named person owes money, and
// here there is no person yet. It waits in this table until a manager says who
// it was, and only then is the charge posted, to them. The row stays afterwards
// as the record of who decided that, and when.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debts_to_review', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();

            // One sale, one debt: a repeated sync finds the row already here.
            $table->foreignId('pos_sale_id')->unique()->constrained('pos_sales')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);

            // Whatever the till did send, to help work out who it was.
            $table->string('sent_name', 100)->nullable();
            $table->string('sent_phone', 50)->nullable();

            $table->foreignId('assigned_customer_id')->nullable()->constrained('pos_customers')->nullOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamps();

            $table->index(['vendor_id', 'assigned_at']);
        });

        // Any debt already sitting on an "Unknown customer". Never throws, for
        // the reason given on the phone migration: deploy.sh has already pulled
        // the new code by now.
        try {
            $result = app(UnknownCustomerDebts::class)->move();
            $message = "Debts moved from \"Unknown customer\" to Needs review: {$result['moved']}."
                .($result['left'] ? " Left alone because something was already paid on them: {$result['left']}." : '');
        } catch (Throwable $e) {
            $message = 'Debts on "Unknown customer" could not be moved to Needs review: '.$e->getMessage();
        }

        Log::info($message);

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            fwrite(STDOUT, "\n  {$message}\n\n");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('debts_to_review');
    }
};

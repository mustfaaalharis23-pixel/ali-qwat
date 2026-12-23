<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A payment's money no longer reaches the accountant's box when it is recorded: it is held on the user who recorded it
     * (holder_id) until a cashier money transfer moves it (transfer_invoice_id), so a new payment has no withdrawal invoice of its own
     * (invoice_id). The payments already recorded keep their invoice and both new columns empty: their money already reached the accountant.
     */
    public function up(): void
    {
        Schema::table('customer_payments', function (Blueprint $table): void {
            $table->foreignId('invoice_id')->nullable()->change();
            $table->foreignId('holder_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->foreignId('transfer_invoice_id')->nullable()->after('invoice_id')->constrained('invoices')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('transfer_invoice_id');
            $table->dropConstrainedForeignId('holder_id');
        });

        Schema::table('customer_payments', function (Blueprint $table): void {
            $table->foreignId('invoice_id')->nullable(false)->change();
        });
    }
};

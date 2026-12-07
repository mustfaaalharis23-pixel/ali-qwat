<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A purchase invoice has one yuan rate again, changed at any time by a user allowed to change it: the rate it was bought at and the
 * moment a rate was fixed on receiving it in Iraq are no longer kept. The invoice's exchange_rate stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn(['initial_exchange_rate', 'exchange_rate_fixed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->double('initial_exchange_rate')->nullable()->after('exchange_rate');
            $table->timestamp('exchange_rate_fixed_at')->nullable()->after('exchange_rate_source');
        });
    }
};

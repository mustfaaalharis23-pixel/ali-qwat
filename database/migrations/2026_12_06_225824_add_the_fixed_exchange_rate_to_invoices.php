<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A purchase invoice's rate is fixed when its goods are received in Iraq: from then on its exchange_rate is that day's rate, and
 * initial_exchange_rate keeps the rate it was bought at. An invoice already received counts as fixed at the rate it has, so
 * nothing about it changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->double('initial_exchange_rate')->nullable()->after('exchange_rate');
            $table->timestamp('exchange_rate_fixed_at')->nullable()->after('exchange_rate_source');
        });

        DB::table('invoices')->whereNotNull('stage')->update(['initial_exchange_rate' => DB::raw('exchange_rate')]);
        DB::table('invoices')->where('stage', 'received')->update(['exchange_rate_fixed_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn(['initial_exchange_rate', 'exchange_rate_fixed_at']);
        });
    }
};

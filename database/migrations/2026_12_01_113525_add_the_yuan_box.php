<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The yuan box: the yuan held in China for paying the suppliers. Dollars sent there are an output invoice under the one
 * "تحويل للصين" description, which keeps the yuan they were changed into, and every payoff keeps what its yuan cost in dollars.
 * A payoff saved before the box cost what its invoice's rate says, so it has no exchange difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_descriptions', function (Blueprint $table): void {
            $table->boolean('is_yuan_transfer')->default(false);
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->decimal('amount_cny', 16, 2)->nullable();
        });

        Schema::table('payoffs', function (Blueprint $table): void {
            $table->decimal('cost_usd', 16, 2)->default(0);
        });

        DB::statement('UPDATE payoffs SET cost_usd = COALESCE(ROUND((payoffs.amount / NULLIF(invoices.exchange_rate, 0))::numeric, 2), 0)
            FROM invoices WHERE invoices.id = payoffs.invoice_id');

        $generalDescriptionId = DB::table('general_descriptions')->insertGetId([
            'name' => 'تحويل للصين',
            'type' => 'output',
            'is_yuan_transfer' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('specific_descriptions')->insert([
            'general_description_id' => $generalDescriptionId,
            'name' => 'تحويل للصين',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $generalDescriptionIds = DB::table('general_descriptions')->where('is_yuan_transfer', true)->pluck('id');

        DB::table('specific_descriptions')->whereIn('general_description_id', $generalDescriptionIds)->delete();
        DB::table('general_descriptions')->whereIn('id', $generalDescriptionIds)->delete();

        Schema::table('payoffs', function (Blueprint $table): void {
            $table->dropColumn('cost_usd');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('amount_cny');
        });

        Schema::table('general_descriptions', function (Blueprint $table): void {
            $table->dropColumn('is_yuan_transfer');
        });
    }
};

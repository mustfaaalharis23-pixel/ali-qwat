<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sale keeps the dollar rate in dinars of its day, written the way the market writes it (170 = 100 $ for 170,000 dinars).
 * The dinars a cashier changes into dollars are rarely worth what they were sold for, so the difference has its own
 * description, "فرق صرف", under the same revenues as the cash transfer, and a line under it is saved on the transfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('dinar_rate', 8, 2)->nullable();
        });

        Schema::table('specific_descriptions', function (Blueprint $table): void {
            $table->boolean('is_exchange_difference')->default(false);
        });

        $revenuesId = DB::table('specific_descriptions')->where('transfer_type', 'cash')->orderBy('id')->value('general_description_id');

        if ($revenuesId !== null) {
            DB::table('specific_descriptions')->insert([
                'general_description_id' => $revenuesId,
                'name' => 'فرق صرف',
                'is_exchange_difference' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('specific_descriptions')->where('is_exchange_difference', true)->delete();

        Schema::table('specific_descriptions', function (Blueprint $table): void {
            $table->dropColumn('is_exchange_difference');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('dinar_rate');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sale is priced in dinars, every line rounded up to 250 dinars, so the lines add up to what the customer pays. Each line keeps
 * its dinars, and the order keeps its discount in dinars and what it comes to in dinars, which is what the cashier takes.
 * Orders sold before this have their dinars worked out once from their dollars at their own rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('total_dinars', 16, 0)->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('discount_dinars', 16, 0)->nullable();
            $table->decimal('total_dinars', 16, 0)->nullable();
        });

        DB::statement('UPDATE order_items SET total_dinars = CEIL(order_items.total_price * orders.dinar_rate * 10 / 250) * 250
            FROM orders WHERE orders.id = order_items.order_id AND orders.dinar_rate IS NOT NULL');

        DB::statement('UPDATE orders SET discount_dinars = ROUND(COALESCE((SELECT SUM(discount) FROM order_items
            WHERE order_items.order_id = orders.id AND order_items.deleted_at IS NULL), 0) * dinar_rate * 10)
            WHERE dinar_rate IS NOT NULL');

        DB::statement('UPDATE orders SET total_dinars = COALESCE((SELECT SUM(total_dinars) FROM order_items
            WHERE order_items.order_id = orders.id AND order_items.deleted_at IS NULL), 0) - discount_dinars
            WHERE dinar_rate IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['discount_dinars', 'total_dinars']);
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('total_dinars');
        });
    }
};

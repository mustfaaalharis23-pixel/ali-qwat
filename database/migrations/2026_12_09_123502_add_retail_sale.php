<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Selling by the piece: an item keeps its own price of one piece, or none to sell a piece at its dozen's price ÷ 12,
 * and an order is sold wholesale (whole packets at the dozen's price) or retail (any pieces at the piece's price).
 * Every order sold before this was a wholesale one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->decimal('piece_sale_price', 16, 2)->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('sale_type')->default('wholesale');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('sale_type');
        });

        Schema::table('items', function (Blueprint $table): void {
            $table->dropColumn('piece_sale_price');
        });
    }
};

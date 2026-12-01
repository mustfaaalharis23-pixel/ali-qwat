<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The ready color sets of a packet: a name and the pieces of each color in one packet (20 or 24 in all), picked in a purchase
     * line to fill its packet's colors at once. The line copies them, so changing a set later never changes a saved line.
     */
    public function up(): void
    {
        Schema::create('color_sets', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->unsignedTinyInteger('pieces')->index();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('color_color_set', function (Blueprint $table): void {
            $table->foreignId('color_set_id')->constrained()->cascadeOnDelete();
            $table->foreignId('color_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('pieces');
            $table->primary(['color_set_id', 'color_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('color_color_set');
        Schema::dropIfExists('color_sets');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The shared cartons of a purchase invoice: each is one carton that holds packets of several items, with its number on the
     * invoice, the packets it holds when it is full, and its space in CBM.
     */
    public function up(): void
    {
        Schema::create('shared_cartons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->double('boxes_per_carton');
            $table->double('carton_cbm');
            $table->timestamps();
            $table->unique(['invoice_id', 'number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shared_cartons');
    }
};

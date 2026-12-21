<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A purchase line now says which shared carton of its invoice it is in, instead of only that it shares one. The lines already
     * marked get a shared carton for each packing they have on their invoice, and keep their costs.
     */
    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->foreignId('shared_carton_id')->nullable()->constrained()->nullOnDelete();
        });

        DB::table('invoice_items')
            ->where('shares_carton', true)
            ->whereNull('deleted_at')
            ->whereNotNull(['boxes_per_carton', 'carton_cbm'])
            ->orderBy('id')
            ->get(['id', 'invoice_id', 'boxes_per_carton', 'carton_cbm'])
            ->groupBy('invoice_id')
            ->each(fn ($lines, int $invoiceId) => $lines
                ->groupBy(fn (object $line): string => "{$line->boxes_per_carton}|{$line->carton_cbm}")
                ->values()
                ->each(function ($sameCarton, int $index) use ($invoiceId): void {
                    $cartonId = DB::table('shared_cartons')->insertGetId([
                        'invoice_id' => $invoiceId,
                        'number' => $index + 1,
                        'boxes_per_carton' => $sameCarton->first()->boxes_per_carton,
                        'carton_cbm' => $sameCarton->first()->carton_cbm,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    DB::table('invoice_items')->whereIn('id', $sameCarton->pluck('id'))->update(['shared_carton_id' => $cartonId]);
                }));

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropColumn('shares_carton');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->boolean('shares_carton')->default(false);
        });

        DB::table('invoice_items')->whereNotNull('shared_carton_id')->update(['shares_carton' => true]);

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('shared_carton_id');
        });
    }
};

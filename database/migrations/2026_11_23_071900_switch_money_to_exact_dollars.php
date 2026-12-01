<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The dollar is the official currency, and it has cents, so money is stored as exact decimals: amounts to the cent, and
 * the cost of one piece to four decimals. A purchase line also keeps its final cost of a piece in dollars, which is the item's cost.
 */
return new class extends Migration
{
    /**
     * @var array<string, list<string>>
     */
    private const array AMOUNTS = [
        'items' => ['sale_price', 'cost_price', 'last_cost_price'],
        'invoice_items' => ['price'],
        'invoices' => ['amount', 'paid_amount', 'remaining'],
        'payoffs' => ['amount'],
        'orders' => ['amount', 'total_amount', 'paid_amount', 'remaining', 'down_payment', 'weekly_payment', 'total_cost', 'profit'],
        'order_items' => ['price', 'total_price', 'discount', 'cost_price', 'total_cost', 'profit'],
        'customer_payments' => ['amount'],
        'customer_payment_orders' => ['amount'],
    ];

    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->decimal('final_unit_cost_usd', 16, 4)->nullable();
        });

        foreach (self::AMOUNTS as $table => $columns) {
            $this->changeTypes($table, $columns, 'numeric(16,2)', fn (string $column): string => "round(\"{$column}\"::numeric, 2)");
        }

        $this->changeTypes('batches', ['purchase_price'], 'numeric(16,4)', fn (string $column): string => "round(\"{$column}\"::numeric, 4)");
    }

    public function down(): void
    {
        foreach ([...self::AMOUNTS, 'batches' => ['purchase_price']] as $table => $columns) {
            $this->changeTypes($table, $columns, 'double precision', fn (string $column): string => "\"{$column}\"::double precision");
        }

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropColumn('final_unit_cost_usd');
        });
    }

    /**
     * Changes the type of the table's columns in one statement, keeping their defaults and whether they can be empty.
     *
     * @param  list<string>  $columns
     * @param  Closure(string): string  $converted
     */
    private function changeTypes(string $table, array $columns, string $type, Closure $converted): void
    {
        $changes = array_map(fn (string $column): string => "ALTER COLUMN \"{$column}\" TYPE {$type} USING {$converted($column)}", $columns);

        DB::statement("ALTER TABLE \"{$table}\" ".implode(', ', $changes));
    }
};

<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\SharedCarton;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SharedCarton>
 */
class SharedCartonFactory extends Factory
{
    /**
     * Define the model's default state: the first shared carton of a purchase invoice, which holds 20 packets in 0.1 CBM.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory()->purchase(),
            'number' => 1,
            'boxes_per_carton' => 20,
            'carton_cbm' => 0.1,
        ];
    }
}

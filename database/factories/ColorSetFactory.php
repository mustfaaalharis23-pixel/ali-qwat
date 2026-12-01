<?php

namespace Database\Factories;

use App\Models\ColorSet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ColorSet>
 */
class ColorSetFactory extends Factory
{
    /**
     * Define the model's default state: a set with a name no other set has, for a packet of 20.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'pieces' => 20,
        ];
    }

    /**
     * A set of these colors, with the pieces of each in one packet: [color id => pieces].
     *
     * @param  array<int, int>  $piecesByColor
     */
    public function withColors(array $piecesByColor): static
    {
        return $this->state(['pieces' => array_sum($piecesByColor)])
            ->afterCreating(fn (ColorSet $set) => $set->colors()->sync(
                array_map(fn (int $pieces): array => ['pieces' => $pieces], $piecesByColor),
            ));
    }
}

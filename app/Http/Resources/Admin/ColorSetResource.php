<?php

namespace App\Http\Resources\Admin;

use App\Http\Controllers\Admin\Concerns\ListsRecords;
use App\Models\Color;
use App\Models\ColorSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ColorSet
 */
class ColorSetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'pieces' => (int) $this->pieces,
            'colors' => array_map(fn (array $color): array => [...$color, 'swatch' => Color::swatch($color['color'])], self::colorsOf($this->resource)),
            'created_at' => $this->created_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'can' => ListsRecords::abilitiesOf($this->resource),
        ];
    }

    /**
     * The colors of the set with their pieces in one packet, as a purchase line copies them.
     *
     * @return list<array{color_id: int, color: string, pieces: int}>
     */
    public static function colorsOf(ColorSet $set): array
    {
        return $set->colors->map(fn (Color $color): array => [
            'color_id' => $color->id,
            'color' => $color->name,
            'pieces' => (int) $color->pivot->pieces,
        ])->values()->all();
    }

    /**
     * The set in one line, as the purchase line's picker writes it under its name: Black × 8 · Brown × 6 · Gold × 6.
     */
    public static function describe(ColorSet $set): string
    {
        return $set->colors->map(fn (Color $color): string => $color->name.' × '.(int) $color->pivot->pieces)->implode(' · ');
    }
}

<?php

namespace App\Models;

use Database\Factories\ColorSetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A ready color set of a packet, such as "Classic 20": black 8, brown 6, gold 6. Its pieces fill a whole packet (20 or 24), and
 * a purchase line picks it to write its packet's colors at once; the line copies them, so changing a set never changes a line.
 */
#[Fillable(['name', 'pieces'])]
class ColorSet extends BaseModel
{
    /** @use HasFactory<ColorSetFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The colors of the set with their pieces in one packet, in the order they were added.
     *
     * @return BelongsToMany<Color, $this>
     */
    public function colors(): BelongsToMany
    {
        return $this->belongsToMany(Color::class)->withPivot('pieces')->orderBy('colors.id');
    }
}

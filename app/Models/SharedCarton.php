<?php

namespace App\Models;

use Database\Factories\SharedCartonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One carton of a purchase invoice that holds packets of several items. It is written once, with its number on the invoice, the
 * packets it holds when it is full, and its space in CBM, and the lines in it divide it between them, its empty space too, each by
 * its packets.
 */
#[Fillable([
    'number',
    'boxes_per_carton',
    'carton_cbm',
])]
class SharedCarton extends BaseModel
{
    /** @use HasFactory<SharedCartonFactory> */
    use HasFactory;

    /**
     * The largest number a shared carton may have on its invoice.
     */
    public const int MAX_NUMBER = 9999;

    /**
     * The lines in the carton take its packing, so changing it writes them again with their costs.
     */
    protected static function booted(): void
    {
        static::updated(function (SharedCarton $carton): void {
            if ($carton->wasChanged(['boxes_per_carton', 'carton_cbm'])) {
                InvoiceItem::divideSharedCartons([$carton->id]);
            }
        });
    }

    /**
     * The purchase invoice this carton is on.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * The lines in this carton.
     *
     * @return HasMany<InvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'boxes_per_carton' => 'float',
            'carton_cbm' => 'float',
        ];
    }
}

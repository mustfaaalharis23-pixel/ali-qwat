<?php

namespace App\Enums;

use App\Enums\Contracts\HasLabel;
use App\Models\Item;
use Illuminate\Support\Number;

/**
 * What a line is sold in: a wholesale line by the whole packet, which holds the item's pieces per packet (20 or 24), so its size
 * comes from the item, and a retail line by the piece. The line's pieces are its packets × that size, or its pieces,
 * and its price is per dozen either way.
 */
enum Package: string implements HasLabel
{
    case Packet = 'packet';
    case Piece = 'piece';

    public function getLabel(): string
    {
        return __("orders.packages.{$this->value}");
    }

    /**
     * How many pieces one of this package holds for this item: one for a piece, else the item's pieces per packet,
     * or null when the item has no packet size, so it is not sold.
     */
    public function sizeFor(?Item $item): ?int
    {
        if ($this === self::Piece) {
            return 1;
        }

        return $item?->pieces_per_packet === null ? null : (int) $item->pieces_per_packet;
    }

    /**
     * These pieces as packages of the given size, to be read on the invoice: 140 pieces with a packet of 20 is "7 packets",
     * and 5 pieces sold by the piece are "5 pieces".
     */
    public function describe(float $pieces, int $size): string
    {
        $count = round($pieces / max($size, 1), 2);

        return trans_choice("orders.package_counts.{$this->value}", $count, [
            'count' => Number::format($count, maxPrecision: 2),
        ]);
    }
}

<?php

namespace App\Orders\Checkout;

use App\Models\Item;

/**
 * One sold line of a checkout: the item, the whole packets sold of it (or, for an item without a packet size, its dozens),
 * or on a retail sale the pieces sold of it, the lens power it was sold at (null for an item sold without a power), and the
 * colors in one of its packets (empty for an item sold without colors). Each item's catalog supplies its selling price.
 */
final readonly class CheckoutLine
{
    /**
     * @param  list<array{color_id: int, pieces: float}>  $colors
     */
    public function __construct(
        public int $itemId,
        public float $quantity = 0,
        public ?int $lensPowerId = null,
        public ?int $packets = null,
        public array $colors = [],
        public ?int $pieces = null,
        public ?int $soldColorId = null,
    ) {}

    /**
     * The dozens this line sells of the item: its pieces ÷ the pieces in a dozen, or its packets × the item's pieces per packet
     * ÷ the pieces in a dozen, or its given dozens for a line without either.
     */
    public function dozensFor(Item $item): float
    {
        if ($this->pieces !== null) {
            return $this->pieces / Item::PIECES_IN_A_DOZEN;
        }

        if ($this->packets === null) {
            return $this->quantity;
        }

        return $this->packets * (float) $item->pieces_per_packet / Item::PIECES_IN_A_DOZEN;
    }

    /**
     * A new retail line uses the item's piece price, expressed per dozen. A line using
     * the catalog's dozen price takes that amount directly to preserve its precision.
     */
    public function dozenPriceFor(Item $item): float
    {
        if ($this->pieces === null || $item->piece_sale_price === null) {
            return (float) $item->sale_price;
        }

        return round((float) $item->piece_sale_price * Item::PIECES_IN_A_DOZEN, 2);
    }
}

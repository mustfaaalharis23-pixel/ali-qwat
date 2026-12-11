<?php

namespace App\Enums;

use App\Enums\Contracts\HasColor;
use App\Enums\Contracts\HasLabel;

/**
 * How an order is sold: wholesale, by the whole packet at the item's price of a dozen, or retail, by any number of pieces
 * at the price of one piece, which also sells the loose pieces of an opened packet.
 */
enum OrderSaleType: string implements HasColor, HasLabel
{
    case Wholesale = 'wholesale';
    case Retail = 'retail';

    public function getLabel(): string
    {
        return __("orders.sale_types.{$this->value}");
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Wholesale => 'info',
            self::Retail => 'warning',
        };
    }
}

<?php

namespace App\Metrics;

/**
 * A part as a percentage of its whole, rounded to one decimal: the profit margin percentage (the profit ÷ what the sale came to
 * after its discount) and the discount percentage (the discount ÷ the amount before it). Nothing of nothing is 0.
 * This is the only definition of these percentages.
 */
final class Percentage
{
    public static function of(float $part, float $whole): float
    {
        return $whole <= 0.0 ? 0.0 : round($part / $whole * 100, 1);
    }
}

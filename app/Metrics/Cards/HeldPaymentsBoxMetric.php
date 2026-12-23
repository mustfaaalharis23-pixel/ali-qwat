<?php

namespace App\Metrics\Cards;

use App\Metrics\Calculation;
use App\Metrics\Calculations\ClosureCalculation;
use App\Metrics\Currency;
use App\Metrics\MetricRange;
use App\Metrics\Period;
use App\Models\CustomerPayment;

/**
 * The held payments box in US dollars: the money the customers paid, payments and down payments, that is still on the ones who took it,
 * before a cashier money transfer moves it to the accountant. It is the money held now, so it has only one range, all.
 * The formula comes from CustomerPayment::heldBalance().
 */
class HeldPaymentsBoxMetric extends ValueMetric
{
    protected function label(): string
    {
        return __('metrics.cards.held_payments_box');
    }

    protected function explanation(): string
    {
        return __('metrics.cards_info.held_payments_box.explanation');
    }

    protected function example(): string
    {
        return __('metrics.cards_info.held_payments_box.example');
    }

    protected function calculation(): Calculation
    {
        return new ClosureCalculation(fn (Period $period): float => CustomerPayment::heldBalance($period));
    }

    protected function ranges(): array
    {
        return [MetricRange::All];
    }

    protected function defaultRange(): MetricRange
    {
        return MetricRange::All;
    }

    protected function currency(): ?Currency
    {
        return Currency::UsDollar;
    }
}

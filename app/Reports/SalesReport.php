<?php

namespace App\Reports;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Metrics\Currency;
use App\Metrics\Percentage;
use App\Metrics\Period;
use App\Models\Item;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The sales report: one row per day with sales, showing its cash sales, its postpaid sales, and their total, and for a user
 * who may see the cost the profit its orders kept with its margin percentage (Percentage::of the profit and the total), and
 * under the table the totals of the period. The sales are the orders' total amounts, so a discount is counted.
 * Deleted orders are not counted.
 */
class SalesReport extends Report
{
    public static function uriKey(): string
    {
        return 'sales';
    }

    public static function label(): string
    {
        return __('filament/reports/sales.title');
    }

    public function columns(): array
    {
        return [
            $this->column('day', __('filament/reports/sales.columns.day')),
            $this->column('cash', (string) OrderPaymentType::Cash->getLabel()),
            $this->column('postpaid', (string) OrderPaymentType::Postpaid->getLabel()),
            $this->column('total', __('filament/reports/sales.columns.total')),
            ...($this->seesCost() ? [$this->column('profit', __('filament/reports/sales.columns.profit'))] : []),
        ];
    }

    /**
     * The day is shown as day/month; the year is added only when the period crosses years.
     */
    public function rows(Period $period): array
    {
        $dayFormat = $period->start->year === $period->end->year ? 'd/m' : 'd/m/Y';
        $seesCost = $this->seesCost();

        return $period->applyTo(Order::query(), 'date')
            ->toBase()
            ->selectRaw('date, payment_type, sum(total_amount) as sales, sum(profit) as profit')
            ->groupBy('date', 'payment_type')
            ->orderBy('date')
            ->get()
            ->groupBy(fn (object $sale): string => CarbonImmutable::parse($sale->date)->toDateString())
            ->map(function (Collection $daySales, string $day) use ($dayFormat, $seesCost): array {
                $cash = (float) $daySales->firstWhere('payment_type', OrderPaymentType::Cash->value)?->sales;
                $postpaid = (float) $daySales->firstWhere('payment_type', OrderPaymentType::Postpaid->value)?->sales;
                $profit = round((float) $daySales->sum('profit'), 2);

                return [
                    'day' => CarbonImmutable::parse($day)->format($dayFormat),
                    'cash' => $cash,
                    'postpaid' => $postpaid,
                    'total' => $cash + $postpaid,
                    ...($seesCost ? ['profit' => $profit, 'profit_margin_percentage' => Percentage::of($profit, $cash + $postpaid)] : []),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * What each sale type sold in the fetched period, shown under the table: the wholesale and the retail, each with its sales
     * (the orders' total amounts, as the table counts them) and, for a user who may see the cost, the profit its orders kept and
     * its margin percentage.
     * Nothing when the period sold nothing. Deleted orders are not counted.
     *
     * @return list<array{type: string, label: string, color: string, sales: float, profit?: float, profit_margin_percentage?: float}>
     */
    public function bySaleType(): array
    {
        if ($this->fetchedRows() === []) {
            return [];
        }

        $sales = $this->fetchedPeriod()->applyTo(Order::query(), 'date')
            ->toBase()
            ->selectRaw('sale_type, sum(total_amount) as sales, sum(profit) as profit')
            ->groupBy('sale_type')
            ->get()
            ->keyBy('sale_type');
        $seesCost = $this->seesCost();

        return array_map(function (OrderSaleType $type) use ($sales, $seesCost): array {
            $sold = (float) ($sales->get($type->value)->sales ?? 0);
            $profit = (float) ($sales->get($type->value)->profit ?? 0);

            return [
                'type' => $type->value,
                'label' => $type->getLabel(),
                'color' => $type->getColor(),
                'sales' => $sold,
                ...($seesCost ? ['profit' => $profit, 'profit_margin_percentage' => Percentage::of($profit, $sold)] : []),
            ];
        }, OrderSaleType::cases());
    }

    /**
     * The cash total, the postpaid total, and both together, in the colors of their payment types.
     */
    public function totals(array $rows): array
    {
        $rows = collect($rows);

        return [
            [
                'label' => __('filament/reports/sales.totals.cash'),
                'value' => $rows->sum('cash'),
                'color' => OrderPaymentType::Cash->getColor(),
                'currency' => Currency::UsDollar,
            ],
            [
                'label' => __('filament/reports/sales.totals.postpaid'),
                'value' => $rows->sum('postpaid'),
                'color' => OrderPaymentType::Postpaid->getColor(),
                'currency' => Currency::UsDollar,
            ],
            [
                'label' => __('filament/reports/sales.totals.total'),
                'value' => $rows->sum('total'),
                'color' => 'primary',
                'currency' => Currency::UsDollar,
            ],
        ];
    }

    /**
     * Whether the signed-in user may see what the items cost, so the profit and its margin show.
     */
    private function seesCost(): bool
    {
        return Gate::allows('viewCostPrice', Item::class);
    }
}

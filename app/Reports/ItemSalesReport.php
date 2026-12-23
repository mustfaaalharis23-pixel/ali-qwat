<?php

namespace App\Reports;

use App\Metrics\Currency;
use App\Metrics\Percentage;
use App\Metrics\Period;
use App\Models\Item;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The item sales report: the items sold inside the period, each with its picture, its rank, its sold quantity, its sales
 * amount, and for a user who may see the cost the profit its lines kept with its margin percentage of what the lines came to
 * after their discounts, sorted by the chosen sort ($data['sort']): the most sold quantity or the most sold value. Under the
 * table is the total sales amount of the items. The amount is the sum of the order lines' total prices. Deleted orders and
 * deleted lines are not counted.
 */
class ItemSalesReport extends Report
{
    public static function uriKey(): string
    {
        return 'item-sales';
    }

    public static function label(): string
    {
        return __('filament/reports/item_sales.title');
    }

    public function columns(): array
    {
        return [
            $this->column('rank', '#'),
            $this->column('item', __('filament/reports/item_sales.columns.item')),
            $this->column('quantity', __('filament/reports/item_sales.columns.quantity')),
            $this->column('packets', __('filament/reports/item_sales.columns.packets')),
            $this->column('amount', __('filament/reports/item_sales.columns.amount')),
            ...($this->seesCost() ? [$this->column('profit', __('filament/reports/item_sales.columns.profit'))] : []),
        ];
    }

    public function rows(Period $period): array
    {
        [$first, $second] = $this->sortBy() === 'amount'
            ? ['sold_amount', 'sold_quantity']
            : ['sold_quantity', 'sold_amount'];

        $sales = OrderItem::query()
            ->whereNotNull('item_id')
            ->whereHas('order', fn (Builder $query): Builder => $period->applyTo($query, 'date'))
            ->toBase()
            ->selectRaw('item_id, sum(quantity) as sold_quantity, sum(pieces) as sold_pieces, sum(total_price) as sold_amount, sum(discount) as discount, sum(profit) as profit')
            ->groupBy('item_id')
            ->orderByDesc($first)
            ->orderByDesc($second)
            ->orderBy('item_id')
            ->get();

        $items = Item::withTrashed()->whereIn('id', $sales->pluck('item_id'))->get(['id', 'name', 'image', 'pieces_per_packet'])->keyBy('id');
        $seesCost = $this->seesCost();

        return $sales
            ->values()
            ->map(fn (object $sale, int $index): array => [
                'rank' => $index + 1,
                'item' => $items[$sale->item_id]->name,
                'image_url' => $items[$sale->item_id]->imageUrl(),
                'quantity' => (float) $sale->sold_quantity,
                'packets' => $items[$sale->item_id]->soldPackets((float) $sale->sold_pieces),
                'amount' => (float) $sale->sold_amount,
                ...($seesCost ? [
                    'profit' => round((float) $sale->profit, 2),
                    'profit_margin_percentage' => Percentage::of((float) $sale->profit, (float) $sale->sold_amount - (float) $sale->discount),
                ] : []),
            ])
            ->all();
    }

    public function totals(array $rows): array
    {
        return [
            [
                'label' => __('filament/reports/item_sales.totals.amount'),
                'value' => (float) collect($rows)->sum('amount'),
                'color' => 'primary',
                'currency' => Currency::UsDollar,
            ],
        ];
    }

    /**
     * The chosen sort: amount for the most sold value, otherwise quantity for the most sold quantity.
     */
    private function sortBy(): string
    {
        return ($this->data['sort'] ?? null) === 'amount' ? 'amount' : 'quantity';
    }

    /**
     * Whether the signed-in user may see what the items cost, so the profit and its margin show.
     */
    private function seesCost(): bool
    {
        return Gate::allows('viewCostPrice', Item::class);
    }
}

<?php

namespace App\Reports;

use App\Enums\OrderSaleType;
use App\Metrics\Currency;
use App\Metrics\Percentage;
use App\Metrics\Period;
use App\Models\Item;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/**
 * The item details report: one item ($data['item_id']) inside the period. Its rows are the item's sale lines, newest first, each with
 * its order, date, customer, sale type, quantity in its own unit (whole packets on a wholesale order, pieces on a retail one), the price
 * of that unit, its amount (the line's total price, as the item sales report counts it), its share of its order's discount, what it
 * came to after the discount (net), and the profit the line froze, which is after the discount. The discount and the net are not a cost,
 * so they show to every user who may open the report.
 * Above the rows the page shows the item itself and what each sale type sold of it in the period (summary()), so its totals are
 * the Excel file's last lines only. The profit, the cost, and the purchase prices show only to a user who may see what the items cost.
 * Without a chosen item the report is empty. Deleted orders and deleted lines are not counted.
 */
class ItemDetailsReport extends Report
{
    /**
     * The chosen item, kept once it is read, so the rows, the summary, and the item do not read it again.
     */
    protected ?Item $chosenItem = null;

    public static function uriKey(): string
    {
        return 'item-details';
    }

    public static function label(): string
    {
        return __('filament/reports/item_details.title');
    }

    public function columns(): array
    {
        return [
            $this->column('order', __('filament/reports/item_details.columns.order')),
            $this->column('date', __('filament/reports/item_details.columns.date')),
            $this->column('customer', __('filament/reports/item_details.columns.customer')),
            $this->column('sale_type', __('filament/reports/item_details.columns.sale_type')),
            $this->column('quantity', __('filament/reports/item_details.columns.quantity')),
            $this->column('unit_price', __('filament/reports/item_details.columns.unit_price')),
            $this->column('amount', __('filament/reports/item_details.columns.amount')),
            $this->column('discount', __('filament/reports/item_details.columns.discount')),
            $this->column('net', __('filament/reports/item_details.columns.net')),
            ...($this->seesCost() ? [$this->column('profit', __('filament/reports/item_details.columns.profit'))] : []),
        ];
    }

    public function rows(Period $period): array
    {
        $item = $this->item();

        if ($item === null) {
            return [];
        }

        $seesCost = $this->seesCost();

        return OrderItem::query()
            ->where('item_id', $item->id)
            ->whereHas('order', fn (Builder $query): Builder => $period->applyTo($query, 'date'))
            ->with(['order.customer' => fn (BelongsTo $query): BelongsTo => $query->withTrashed()])
            ->get()
            ->sortBy([
                fn (OrderItem $first, OrderItem $second): int => $second->order->date <=> $first->order->date,
                fn (OrderItem $first, OrderItem $second): int => $second->order_id <=> $first->order_id,
            ])
            ->values()
            ->map(function (OrderItem $line) use ($item, $seesCost): array {
                $saleType = $line->order->sale_type;
                $pieces = (int) $line->pieces;
                $isRetail = $saleType === OrderSaleType::Retail;
                $packetSize = max(1, (int) ($line->package_size > 1 ? $line->package_size : $item->pieces_per_packet));

                return [
                    'order' => $line->order_id,
                    'date' => $line->order->date->toDateString(),
                    'customer' => $line->order->customer?->name,
                    'sale_type' => $saleType->getLabel(),
                    'sale_type_value' => $saleType->value,
                    'quantity' => $isRetail
                        ? trans_choice('orders.package_counts.piece', $pieces, ['count' => $pieces])
                        : trans_choice('orders.package_counts.packet', $packets = (int) round($pieces / $packetSize), ['count' => $packets]),
                    'pieces' => $pieces,
                    'dozens' => round($pieces / Item::PIECES_IN_A_DOZEN, 2),
                    'unit_price' => $isRetail ? round((float) $line->price / Item::PIECES_IN_A_DOZEN, 2) : (float) $line->price,
                    'amount' => (float) $line->total_price,
                    'discount' => round((float) $line->discount, 2),
                    'discount_percentage' => Percentage::of((float) $line->discount, (float) $line->total_price),
                    'net' => $net = round((float) $line->total_price - (float) $line->discount, 2),
                    ...($seesCost ? ['profit' => (float) $line->profit, 'profit_margin_percentage' => Percentage::of((float) $line->profit, $net)] : []),
                ];
            })
            ->all();
    }

    /**
     * The Excel file's last lines: the sales of each sale type and of both, the discount on them and the net sales after it, and
     * the profits for a user who may see the cost.
     */
    public function totals(array $rows): array
    {
        $rows = collect($rows);
        $ofType = fn (OrderSaleType $type, string $column): float => (float) $rows->where('sale_type_value', $type->value)->sum($column);
        $totals = [
            ['label' => __('filament/reports/item_details.totals.wholesale_sales'), 'value' => $ofType(OrderSaleType::Wholesale, 'amount'), 'color' => OrderSaleType::Wholesale->getColor(), 'currency' => Currency::UsDollar],
            ['label' => __('filament/reports/item_details.totals.retail_sales'), 'value' => $ofType(OrderSaleType::Retail, 'amount'), 'color' => OrderSaleType::Retail->getColor(), 'currency' => Currency::UsDollar],
            ['label' => __('filament/reports/item_details.totals.sales'), 'value' => (float) $rows->sum('amount'), 'color' => 'primary', 'currency' => Currency::UsDollar],
            ['label' => __('filament/reports/item_details.totals.discount'), 'value' => round((float) $rows->sum('discount'), 2), 'color' => 'gray', 'currency' => Currency::UsDollar],
            ['label' => __('filament/reports/item_details.totals.net_sales'), 'value' => round((float) $rows->sum('net'), 2), 'color' => 'primary', 'currency' => Currency::UsDollar],
        ];

        if ($this->seesCost()) {
            $totals[] = ['label' => __('filament/reports/item_details.totals.wholesale_profit'), 'value' => $ofType(OrderSaleType::Wholesale, 'profit'), 'color' => 'success', 'currency' => Currency::UsDollar];
            $totals[] = ['label' => __('filament/reports/item_details.totals.retail_profit'), 'value' => $ofType(OrderSaleType::Retail, 'profit'), 'color' => 'success', 'currency' => Currency::UsDollar];
            $totals[] = ['label' => __('filament/reports/item_details.totals.profit'), 'value' => (float) $rows->sum('profit'), 'color' => 'success', 'currency' => Currency::UsDollar];
        }

        return $totals;
    }

    /**
     * The page shows the summary of the sale types its own way, so the totals stay for the Excel file.
     */
    public function hasTotalsCards(): bool
    {
        return false;
    }

    /**
     * What each sale type sold of the item in the fetched period (Item::salesByType), without the profit for a user who may not
     * see the cost. Nothing without a chosen item or before a period is fetched.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function summary(): ?array
    {
        $item = $this->item();

        if ($item === null || ! $this->hasFetched()) {
            return null;
        }

        $seesCost = $this->seesCost();

        return array_map(
            fn (array $sales): array => $seesCost ? $sales : Arr::except($sales, 'profit'),
            $item->salesByType($this->fetchedPeriod()),
        );
    }

    /**
     * The chosen item as the page heads the report with it: its name, picture, supplier, category, packet, sale prices, what is left
     * of it now and of its packets, and, for a user who may see the cost, its cost and its purchase prices. Nothing without a chosen item.
     *
     * @return array<string, mixed>|null
     */
    public function itemPayload(): ?array
    {
        $item = $this->item()?->loadMissing(['supplier:id,name_ar', 'category:id,name']);

        if ($item === null) {
            return null;
        }

        return [
            'id' => $item->id,
            'name' => $item->name,
            'image_url' => $item->imageUrl(),
            'supplier' => $item->supplier?->name_ar,
            'category' => $item->category?->name,
            'pieces_per_packet' => $item->pieces_per_packet,
            'sale_price' => (float) $item->sale_price,
            'retail_piece_price' => $item->retailPiecePrice(),
            'available_quantity' => (float) $item->available_quantity,
            'stock' => $item->stockBreakdown(),
            ...($this->seesCost() ? [
                'cost_price' => (float) $item->cost_price,
                'piece_cost_price' => Item::piecePrice((float) $item->cost_price),
                'purchase_prices' => [
                    'last' => (float) $item->cost_price,
                    'average' => $item->averagePurchasePrice(),
                    'highest' => $item->highestPurchasePrice(),
                    'lowest' => $item->lowestPurchasePrice(),
                ],
            ] : []),
        ];
    }

    /**
     * The chosen item, a deleted one included, read once. Nothing when no item is chosen.
     */
    protected function item(): ?Item
    {
        $id = $this->data['item_id'] ?? null;

        if ($id === null) {
            return null;
        }

        return $this->chosenItem ??= Item::withTrashed()->find((int) $id);
    }

    /**
     * Whether the signed-in user may see what the items cost, so the profit, the cost, and the purchase prices show.
     */
    protected function seesCost(): bool
    {
        return Gate::allows('viewCostPrice', Item::class);
    }
}

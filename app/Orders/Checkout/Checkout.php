<?php

namespace App\Orders\Checkout;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Enums\Package;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Orders\PayCustomerDebt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Checkout
{
    /**
     * The sale: checks the customer, the payment type, the items' prices, the down payment, and the weekly payment,
     * then saves the order, its items, and its down payment together, so either all of them are saved or none is.
     * A wholesale sale uses the item's catalog price per dozen. A retail sale uses its catalog price per piece,
     * or its price per dozen divided by twelve. Both must cover the item's cost.
     * The order's discount is spread over its lines once they are saved.
     * The sale keeps the dollar rate in dinars it was given, or the rate of the last sale, and it must be one the market writes.
     *
     * @throws ValidationException
     */
    public function handle(User $user, CheckoutData $data): Order
    {
        $this->ensureCustomerExists($data);
        $this->ensureCustomerCanTakeAnOrder($data);
        $this->ensurePaymentTypeIsGiven($data);

        $dinarRate = $data->dinarRate ?? Order::latestDinarRate();
        Order::ensureDinarRateIsInTheMarket($dinarRate);

        self::ensureLinesFitTheSaleType($data->saleType, $data->lines);

        return DB::transaction(function () use ($user, $data, $dinarRate): Order {
            $items = $this->soldItems($data);

            if ($data->saleType === OrderSaleType::Retail) {
                self::ensurePiecePricesFit($data->lines, $items);
            } else {
                $this->ensureItemsCanBeSold($items);
            }

            $this->ensureDownPaymentFits($data, $items, $dinarRate);
            $this->ensureWeeklyPaymentFits($data, $items, $dinarRate);

            $order = $this->createOrder($user, $data, $dinarRate);

            foreach ($data->lines as $line) {
                $this->addLine($order, $items->findOrFail($line->itemId), $line);
            }

            $order->applyDiscount($data->discount, $data->discountDinars);

            if ($data->downPayment !== null) {
                app(PayCustomerDebt::class)->downPayment($user, $order, $data->downPayment);
            }

            return $order;
        });
    }

    /**
     * A down payment is taken with a postpaid sale only, it is more than zero, and it is not more than what the order comes to.
     *
     * @param  Collection<int, Item>  $items
     *
     * @throws ValidationException
     */
    private function ensureDownPaymentFits(CheckoutData $data, Collection $items, float $dinarRate): void
    {
        if ($data->downPayment === null) {
            return;
        }

        if ($data->paymentType !== OrderPaymentType::Postpaid) {
            throw ValidationException::withMessages([
                'down_payment' => __('orders.validation.down_payment_postpaid_only'),
            ]);
        }

        if ($data->downPayment <= 0) {
            throw ValidationException::withMessages([
                'down_payment' => __('orders.validation.down_payment_must_be_positive'),
            ]);
        }

        if ($data->downPayment > $this->orderAmount($data, $items, $dinarRate) + 0.0001) {
            throw ValidationException::withMessages([
                'down_payment' => __('orders.validation.down_payment_exceeds_order_amount'),
            ]);
        }
    }

    /**
     * A weekly payment is set on a postpaid sale only, it is more than zero, and it is not more than what is left
     * of the order after the down payment.
     *
     * @param  Collection<int, Item>  $items
     *
     * @throws ValidationException
     */
    private function ensureWeeklyPaymentFits(CheckoutData $data, Collection $items, float $dinarRate): void
    {
        if ($data->weeklyPayment === null) {
            return;
        }

        if ($data->paymentType !== OrderPaymentType::Postpaid) {
            throw ValidationException::withMessages([
                'weekly_payment' => __('orders.validation.weekly_payment_postpaid_only'),
            ]);
        }

        if ($data->weeklyPayment <= 0) {
            throw ValidationException::withMessages([
                'weekly_payment' => __('orders.validation.weekly_payment_must_be_positive'),
            ]);
        }

        if ($data->weeklyPayment > $this->orderAmount($data, $items, $dinarRate) - ($data->downPayment ?? 0) + 0.0001) {
            throw ValidationException::withMessages([
                'weekly_payment' => __('orders.validation.weekly_payment_exceeds_remaining'),
            ]);
        }
    }

    /**
     * What the order comes to in dollars, as the order will work it out: each line priced in dinars at the sale's rate
     * (see Order::lineInDinars()) and back in dollars, less the discount (typed in dinars, or in dollars).
     *
     * @param  Collection<int, Item>  $items
     */
    private function orderAmount(CheckoutData $data, Collection $items, float $dinarRate): float
    {
        $dinarsPerDollar = $dinarRate * 10;

        $lines = array_sum(array_map(
            function (CheckoutLine $line) use ($items, $dinarRate, $dinarsPerDollar): float {
                $item = $items->findOrFail($line->itemId);
                $pieces = (int) round($line->dozensFor($item) * Item::PIECES_IN_A_DOZEN);

                $price = $line->dozenPriceFor($item);
                $unitPrice = $line->pieces === null ? null : Order::priceInDinars($price, $dinarRate, Item::PIECES_IN_A_DOZEN);

                return round(Order::lineInDinars($price, $pieces, $dinarRate, $unitPrice) / $dinarsPerDollar, 2);
            },
            $data->lines,
        ));
        $discount = $data->discountDinars !== null ? round($data->discountDinars / $dinarsPerDollar, 2) : $data->discount;

        return round($lines - $discount, 2);
    }

    /**
     * An invoice-by-invoice customer takes a new order, cash or postpaid, only when they owe nothing.
     *
     * @throws ValidationException
     */
    private function ensureCustomerCanTakeAnOrder(CheckoutData $data): void
    {
        $customer = Customer::query()->findOrFail($data->customerId);

        if ($customer->is_invoice_by_invoice && $customer->debt() > 0.0001) {
            throw ValidationException::withMessages([
                'customer_id' => __('orders.validation.invoice_by_invoice_customer_has_debt'),
            ]);
        }
    }

    /**
     * There is no order without a customer, and a missing or deleted customer is rejected.
     *
     * @throws ValidationException
     */
    private function ensureCustomerExists(CheckoutData $data): void
    {
        if ($data->customerId === null || ! Customer::query()->whereKey($data->customerId)->exists()) {
            throw ValidationException::withMessages([
                'customer_id' => __('orders.validation.customer_required'),
            ]);
        }
    }

    /**
     * An order without a payment type does not enter the system.
     *
     * @throws ValidationException
     */
    private function ensurePaymentTypeIsGiven(CheckoutData $data): void
    {
        if ($data->paymentType === null) {
            throw ValidationException::withMessages([
                'payment_type' => __('orders.validation.payment_type_required'),
            ]);
        }
    }

    /**
     * The items of the checkout lines, loaded once from the database.
     *
     * @return Collection<int, Item>
     */
    private function soldItems(CheckoutData $data): Collection
    {
        $itemIds = array_values(array_unique(array_map(fn (CheckoutLine $line): int => $line->itemId, $data->lines)));

        return Item::query()->orderBy('id')->lockForUpdate()->findOrFail($itemIds);
    }

    /**
     * A retail sale sells pieces, so each of its lines has pieces, and a wholesale sale sells whole packets, so none of its lines has.
     * The edit of an order checks its lines against the order's own type the same way.
     *
     * @param  list<CheckoutLine>  $lines
     *
     * @throws ValidationException
     */
    public static function ensureLinesFitTheSaleType(OrderSaleType $saleType, array $lines): void
    {
        foreach ($lines as $index => $line) {
            if ($saleType === OrderSaleType::Retail && ($line->packets !== null || ($line->pieces ?? 0) <= 0)) {
                $field = $line->packets !== null ? 'packets' : 'pieces';
                throw ValidationException::withMessages([
                    "lines.{$index}.{$field}" => __('orders.validation.retail_line_unit', ['position' => $index + 1]),
                ]);
            }

            if ($saleType === OrderSaleType::Wholesale && $line->pieces !== null) {
                throw ValidationException::withMessages([
                    "lines.{$index}.pieces" => __('orders.validation.wholesale_line_unit', ['position' => $index + 1]),
                ]);
            }
        }
    }

    /**
     * Every retail line is sold at a piece price more than zero and not below what one piece of its item cost.
     * One line that breaks this rejects the whole order. The edit of a retail order checks its new lines the same way.
     *
     * @param  list<CheckoutLine>  $lines
     * @param  Collection<int, Item>  $items
     *
     * @throws ValidationException
     */
    public static function ensurePiecePricesFit(array $lines, Collection $items): void
    {
        foreach ($lines as $line) {
            $item = $items->findOrFail($line->itemId);
            $dozenPrice = $line->dozenPriceFor($item);

            if ($dozenPrice <= 0) {
                throw ValidationException::withMessages([
                    'items' => __('orders.validation.piece_price_must_be_positive', ['item' => $item->name]),
                ]);
            }

            if ($dozenPrice < (float) $item->cost_price - 0.0001) {
                throw ValidationException::withMessages([
                    'items' => __('orders.validation.piece_price_below_cost', ['item' => $item->name]),
                ]);
            }
        }
    }

    /**
     * Every item needs a sale price, and it cannot be sold for less than its cost price.
     * One item that breaks this rejects the whole order.
     *
     * @param  Collection<int, Item>  $items
     *
     * @throws ValidationException
     */
    private function ensureItemsCanBeSold(Collection $items): void
    {
        foreach ($items as $item) {
            if ($item->sale_price <= 0) {
                throw ValidationException::withMessages([
                    'items' => __('orders.validation.item_without_sale_price', ['item' => $item->name]),
                ]);
            }

            if ($item->sale_price < $item->cost_price) {
                throw ValidationException::withMessages([
                    'items' => __('orders.validation.item_sale_price_below_cost_price', ['item' => $item->name]),
                ]);
            }
        }
    }

    private function createOrder(User $user, CheckoutData $data, float $dinarRate): Order
    {
        return Order::create([
            'customer_id' => $data->customerId,
            'user_id' => $user->id,
            'cashier_id' => $user->id,
            'payment_type' => $data->paymentType,
            'date' => $data->date,
            'notes' => $data->notes,
            'down_payment' => $data->downPayment,
            'weekly_payment' => $data->weeklyPayment,
            'dinar_rate' => $dinarRate,
            'sale_type' => $data->saleType,
        ]);
    }

    /**
     * Sells the line's packets of the item: their pieces are the packets × the item's pieces per packet, at the item's price of a dozen.
     * A retail line is sold by its pieces, at its piece price × 12. A line without either is sold by its dozens.
     * An item without a packet size is not sold by the packet.
     *
     * @throws ValidationException
     */
    private function addLine(Order $order, Item $item, CheckoutLine $line): OrderItem
    {
        if ($line->pieces !== null) {
            return OrderItem::create([
                'order_id' => $order->id,
                'item_id' => $item->id,
                'lens_power_id' => $line->lensPowerId,
                'colors' => $line->colors,
                'sold_color_id' => $line->soldColorId,
                'pieces' => $line->pieces,
                'package' => Package::Piece,
                'price' => $line->dozenPriceFor($item),
            ]);
        }

        if ($line->packets !== null && $item->pieces_per_packet === null) {
            throw ValidationException::withMessages([
                'packets' => __('orders.validation.item_has_no_packet', ['item' => $item->name]),
            ]);
        }

        return OrderItem::create([
            'order_id' => $order->id,
            'item_id' => $item->id,
            'lens_power_id' => $line->lensPowerId,
            'colors' => $line->colors,
            ...($line->packets === null
                ? ['quantity' => $line->quantity]
                : ['pieces' => $line->packets * (int) $item->pieces_per_packet]),
            'price' => $item->sale_price,
        ]);
    }
}

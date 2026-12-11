<?php

namespace App\Models;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Metrics\Period;
use App\Observers\StockObserver;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

#[ObservedBy(StockObserver::class)]
#[Fillable([
    'customer_id',
    'user_id',
    'cashier_id',
    'payment_type',
    'date',
    'notes',
    'down_payment',
    'weekly_payment',
    'dinar_rate',
    'sale_type',
])]
class Order extends BaseModel
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The dollar rate in dinars the first sale starts at, and the lowest and highest the market writes, in thousands of dinars
     * for 100 dollars, like a purchase invoice.
     */
    public const float DEFAULT_DINAR_RATE = 170;

    public const float MIN_DINAR_RATE = 100;

    public const float MAX_DINAR_RATE = 300;

    /**
     * An order is sold wholesale unless it is said to be retail.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'sale_type' => 'wholesale',
    ];

    /**
     * An order that has payments on it cannot be deleted; its payments are deleted first.
     * Deleting an order soft deletes all of its items. It runs after the order is deleted,
     * so the last item is allowed to go with its order.
     */
    protected static function booted(): void
    {
        static::deleting(function (Order $order): void {
            $order->ensureHasNoPayments();
        });

        static::deleted(function (Order $order): void {
            $order->items()->each(fn (OrderItem $item) => $item->delete());
        });
    }

    /**
     * The sales of the payment type inside the period: the sum of its orders' total amounts, only of the given cashier when one is given.
     * The total amount is what the order finally costs, so a discount on the order is counted. Deleted orders are not counted.
     * This is the only definition of the sales of a payment type.
     */
    public static function sales(OrderPaymentType $paymentType, Period $period, ?User $cashier = null): float
    {
        $query = static::query()
            ->where('payment_type', $paymentType)
            ->when($cashier, fn (Builder $query): Builder => $query->where('cashier_id', $cashier->id));

        return (float) $period->applyTo($query, 'date')->sum('total_amount');
    }

    /**
     * The balance of the box of the payment type inside the period: its sales minus the money withdrawn from it,
     * only of the given cashier when one is given. This is the only definition of the balance of a box.
     */
    public static function boxBalance(OrderPaymentType $paymentType, Period $period, ?User $cashier = null): float
    {
        return round(static::sales($paymentType, $period, $cashier) - InvoiceItem::withdrawn($paymentType, $period, $cashier), 2);
    }

    /**
     * The sales of the period, whatever their payment type: the sum of the total amounts of its orders.
     * The total amount is what the order finally costs, so a discount on the order is counted. Deleted orders are not counted.
     * This is the only definition of the sales of a period.
     */
    public static function salesAmount(Period $period): float
    {
        return (float) $period->applyTo(static::query(), 'date')->sum('total_amount');
    }

    /**
     * The profit of the sales inside the period: the sum of the profits its orders kept.
     * Every sale line froze what its item cost the moment it was sold, so the profit of an old sale never moves
     * when a later purchase changes the cost. Deleted orders are not counted.
     * This is the only definition of the profit of the sales.
     */
    public static function salesProfit(Period $period): float
    {
        return (float) $period->applyTo(static::query(), 'date')->sum('profit');
    }

    /**
     * The debts of the customers: postpaid orders that still have a remaining. This is the only definition of a customer debt.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function debts(Builder $query): void
    {
        $query
            ->where('payment_type', OrderPaymentType::Postpaid)
            ->where('remaining', '>', 0);
    }

    /**
     * Sets the amount to the sum of the items' total prices (before their discounts) and the total amount to that minus the items'
     * discounts, then the paid amount and remaining of the total amount, and the order's cost and profit from the costs and profits
     * its items kept, and saves the order.
     * A postpaid order is paid by the allocations of its customer's payments; a cash order is fully paid when it is sold.
     * A deleted order keeps its amounts.
     */
    public function recalculateAmounts(): void
    {
        if ($this->trashed()) {
            return;
        }

        $amount = (float) $this->items()->sum('total_price');
        $totalAmount = round($amount - (float) $this->items()->sum('discount'), 2);
        $paidAmount = $this->payment_type === OrderPaymentType::Postpaid
            ? (float) $this->allocations()->sum('amount')
            : $totalAmount;

        $this->amount = $amount;
        $this->total_amount = $totalAmount;
        $this->paid_amount = $paidAmount;
        $this->remaining = round($totalAmount - $paidAmount, 2);
        $this->total_cost = (float) $this->items()->sum('total_cost');
        $this->profit = (float) $this->items()->sum('profit');

        if ($this->dinar_rate !== null) {
            $this->total_dinars = (float) $this->items()->sum('total_dinars') - (float) ($this->discount_dinars ?? 0);
        }

        $this->save();
    }

    /**
     * Takes the discount off the whole order: it is spread over the order's lines by each line's share of the order's amount, in
     * cents, and the last line takes what is left, so the shares always add up to the discount. Each line keeps its share, so the
     * profit of every item stays true. The discount is never below zero, it is always less than the order's amount, and what the
     * order comes to after it is never below what the order cost us. Then the order's amounts are worked out again.
     * An order sold in dinars keeps its discount in dinars too: given in dinars, it is taken off the dinars exactly as typed and
     * comes off the dollars at the order's rate; given in dollars, it is kept in dinars at the order's rate.
     *
     * @throws ValidationException
     */
    public function applyDiscount(float $discount, ?float $discountDinars = null): void
    {
        if ($this->dinar_rate !== null) {
            $dinarsPerDollar = (float) $this->dinar_rate * 10;
            $discountDinars ??= round($discount * $dinarsPerDollar);
            $discount = round($discountDinars / $dinarsPerDollar, 2);
            $this->discount_dinars = $discountDinars;
        }

        $lines = $this->items()->orderBy('id')->get();
        $amount = (float) $lines->sum('total_price');

        $this->ensureDiscountFits($discount, $amount, (float) $lines->sum('total_cost'));

        $left = $discount;

        foreach ($lines->values() as $index => $line) {
            $share = round($index === $lines->count() - 1 ? $left : $discount * (float) $line->total_price / $amount, 2);
            $left = round($left - $share, 2);

            if (abs((float) $line->discount - $share) > 0.0001) {
                $line->discount = $share;
                $line->save();
            }
        }

        $this->recalculateAmounts();
    }

    /**
     * A discount is never below zero, it is always less than the order's amount, and it never takes the order below its cost.
     *
     * @throws ValidationException
     */
    protected function ensureDiscountFits(float $discount, float $amount, float $cost): void
    {
        if ($discount < 0) {
            throw ValidationException::withMessages([
                'discount' => __('orders.validation.discount_must_not_be_negative'),
            ]);
        }

        if ($discount === 0.0) {
            return;
        }

        if ($discount >= $amount - 0.0001) {
            throw ValidationException::withMessages([
                'discount' => __('orders.validation.discount_more_than_order'),
            ]);
        }

        if ($amount - $discount < $cost - 0.0001) {
            throw ValidationException::withMessages([
                'discount' => __('orders.validation.discount_below_order_cost'),
            ]);
        }
    }

    /**
     * The items of this order.
     *
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * The shares of the customer's payments that paid this order.
     *
     * @return HasMany<CustomerPaymentOrder, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerPaymentOrder::class);
    }

    /**
     * The customer of this order.
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The user who created this order.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Dollars in dinars at a rate written the way the market writes it (170 means 1 $ = 1,700 dinars), to a whole dinar.
     * It is worked out from the exact cents and the exact rate, so a total that ends at half a dinar always goes up.
     */
    public static function inDinars(float $dollars, float $dinarRate): float
    {
        return round(round($dollars * 100) * round($dinarRate * 100) / 1000);
    }

    /**
     * A price in dollars in dinars at the rate, rounded up to 250 dinars, from the exact cents and the exact rate, so the shop never
     * sells for less than the price. A price shared by several units is divided before rounding.
     */
    public static function priceInDinars(float $dollars, float $dinarRate, int $units = 1): float
    {
        return self::stepsOf250Up((int) round($dollars * 100) * (int) round($dinarRate * 100), 250_000 * $units);
    }

    /**
     * A retail line charges its rounded unit price for each piece. Packet sales and older lines
     * without a recorded unit price use the rounded dozen price and round the line up to 250.
     */
    public static function lineInDinars(float $dozenPrice, int $pieces, float $dinarRate, ?float $piecePriceDinars = null): float
    {
        if ($piecePriceDinars !== null) {
            return $piecePriceDinars * $pieces;
        }

        return self::stepsOf250Up((int) self::priceInDinars($dozenPrice, $dinarRate) * $pieces, Item::PIECES_IN_A_DOZEN * 250);
    }

    /**
     * Dinars rounded down to 250, for a discount worked out from a percent, so a seller never gives more than the percent.
     */
    public static function dinarsDownTo250(float $dinars): float
    {
        return floor($dinars / 250 + 1e-9) * 250;
    }

    /**
     * The 250-dinar steps of numerator ÷ per step, rounded up, in dinars. It is worked out in whole numbers, so it is exact.
     */
    private static function stepsOf250Up(int $numerator, int $perStep): float
    {
        return (float) ((intdiv($numerator, $perStep) + ($numerator % $perStep > 0 ? 1 : 0)) * 250);
    }

    /**
     * What the order comes to in dinars, which is what the customer pays: its lines' dinars minus its discount in dinars.
     * Null for an order without a rate.
     */
    public function totalInDinars(): ?float
    {
        return $this->total_dinars === null ? null : (float) $this->total_dinars;
    }

    /**
     * The rate of the last sale that has one, which a sale without a rate takes, or the first rate when there is none yet.
     */
    public static function latestDinarRate(): float
    {
        return (float) (static::query()->whereNotNull('dinar_rate')->latest('id')->value('dinar_rate') ?? self::DEFAULT_DINAR_RATE);
    }

    /**
     * A sale's rate must be one the market writes: the thousands of dinars for 100 dollars, between the lowest and the highest.
     *
     * @throws ValidationException
     */
    public static function ensureDinarRateIsInTheMarket(float $dinarRate): void
    {
        if ($dinarRate >= self::MIN_DINAR_RATE && $dinarRate <= self::MAX_DINAR_RATE) {
            return;
        }

        throw ValidationException::withMessages([
            'dinar_rate' => __('orders.validation.dinar_rate_out_of_the_market', [
                'min' => Number::format(self::MIN_DINAR_RATE),
                'max' => Number::format(self::MAX_DINAR_RATE),
            ]),
        ]);
    }

    /**
     * The cashier's cash sales in dinars: what each order comes to in dinars (see totalInDinars()).
     * Deleted orders and orders without a rate are not counted. This is the only definition of what a cashier took in dinars.
     */
    public static function cashSalesInDinars(User $cashier): float
    {
        return (float) static::query()
            ->where('payment_type', OrderPaymentType::Cash)
            ->where('cashier_id', $cashier->id)
            ->sum('total_dinars');
    }

    /**
     * The cashier who sold this order.
     *
     * @return BelongsTo<User, $this>
     */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /**
     * @throws ValidationException
     */
    protected function ensureHasNoPayments(): void
    {
        if ($this->allocations()->exists()) {
            throw ValidationException::withMessages([
                'order' => __('orders.validation.order_has_payments'),
            ]);
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_type' => OrderPaymentType::class,
            'sale_type' => OrderSaleType::class,
            'date' => 'date',
            'amount' => 'float',
            'total_amount' => 'float',
            'paid_amount' => 'float',
            'remaining' => 'float',
            'down_payment' => 'float',
            'weekly_payment' => 'float',
            'total_cost' => 'float',
            'profit' => 'float',
            'dinar_rate' => 'float',
            'discount_dinars' => 'float',
            'total_dinars' => 'float',
        ];
    }
}

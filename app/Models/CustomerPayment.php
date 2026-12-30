<?php

namespace App\Models;

use App\Enums\OrderPaymentType;
use App\Metrics\Period;
use Database\Factories\CustomerPaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

#[Fillable(['customer_id', 'invoice_id', 'transfer_invoice_id', 'user_id', 'holder_id', 'amount', 'is_down_payment', 'date', 'image', 'notes'])]
class CustomerPayment extends BaseModel
{
    /** @use HasFactory<CustomerPaymentFactory> */
    use HasFactory, SoftDeletes;

    /**
     * A payment is not edited, only deleted. Deleting it deletes its allocations, so its orders get their remaining back.
     * A payment recorded before the money was held has its own withdrawal invoice, deleted with it, so the postpaid box and the
     * accountant's balance go back too. A payment whose held money was already transferred to the accountant is not deleted,
     * so nobody's balance goes below zero; deleting the transfer holds the money again, and then the payment can be deleted.
     * The receipt image is removed from the public disk only when the payment is force deleted.
     */
    protected static function booted(): void
    {
        static::deleting(function (CustomerPayment $payment): void {
            if ($payment->wasTransferred()) {
                throw ValidationException::withMessages([
                    'payment' => __('orders.validation.payment_already_transferred'),
                ]);
            }
        });
        static::deleted(function (CustomerPayment $payment): void {
            $payment->allocations()->each(fn (CustomerPaymentOrder $allocation) => $allocation->delete());
            $payment->invoice?->delete();
        });

        static::forceDeleted(function (CustomerPayment $payment): void {
            if (filled($payment->image)) {
                Storage::disk('public')->delete($payment->image);
            }
        });
    }

    /**
     * The customer who paid.
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The postpaid money withdrawal invoice created with this payment. It is found even when deleted, so a deleted payment still shows it.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    /**
     * The user who holds this payment's money until it is transferred to the accountant: the one who recorded it.
     * The payments recorded before the money was held have none, their money already reached the accountant.
     *
     * @return BelongsTo<User, $this>
     */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_id');
    }

    /**
     * The cashier money transfer that moved this payment's held money to the accountant's box. A deleted transfer is not found,
     * so its payments are held again.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function transferInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'transfer_invoice_id');
    }

    /**
     * The payments whose money is still on the one who recorded them: held, and not moved by a transfer that is not deleted.
     * When the period has an end, a payment transferred after that end was still held at it, so an old moment reads true.
     * This is the only definition of a held payment.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function held(Builder $query, ?Period $period = null): void
    {
        $query
            ->whereNotNull('holder_id')
            ->whereDoesntHave('transferInvoice', fn (Builder $transfer): Builder => $transfer
                ->when($period?->end, fn (Builder $transfer): Builder => $transfer->where('date', '<=', $period->end)));
    }

    /**
     * The payments that were held on the one who recorded them and were then moved to the accountant by a transfer that is not
     * deleted. This is the only definition of a transferred payment.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function transferred(Builder $query): void
    {
        $query->whereNotNull('holder_id')->whereHas('transferInvoice');
    }

    /**
     * The money the customers paid on their postpaid orders inside the period, by the date of the payment, and the profit in it:
     * the down payments included, whoever holds the money now. Each part of a payment carries the profit of the order it paid,
     * by its share of the order's total amount. Deleted payments are not counted.
     * This is the only definition of what the postpaid sales brought in.
     *
     * @return array{amount: float, profit: float}
     */
    public static function receivedIn(Period $period): array
    {
        $profitShares = CustomerPaymentOrder::query()
            ->toBase()
            ->join('orders', 'orders.id', '=', 'customer_payment_orders.order_id')
            ->groupBy('customer_payment_orders.customer_payment_id')
            ->selectRaw('customer_payment_orders.customer_payment_id, SUM(customer_payment_orders.amount * orders.profit / NULLIF(orders.total_amount, 0)) AS profit');

        $sums = $period->applyTo(static::query(), 'customer_payments.date')
            ->toBase()
            ->leftJoinSub($profitShares, 'shares', 'shares.customer_payment_id', '=', 'customer_payments.id')
            ->selectRaw('COALESCE(SUM(customer_payments.amount), 0) AS amount, COALESCE(SUM(shares.profit), 0) AS profit')
            ->first();

        return ['amount' => round((float) $sums->amount, 2), 'profit' => round((float) $sums->profit, 2)];
    }

    /**
     * The money of the payments held inside the period, on whoever took them, or on one holder only.
     * This is the only definition of the held payments box.
     */
    public static function heldBalance(Period $period, ?User $holder = null): float
    {
        return round((float) static::heldInside($period, $holder)->sum('amount'), 2);
    }

    /**
     * The payments held inside the period, on whoever took them or on one holder only, for heldBalance() and the boxes that read it
     * in one query with their own sums.
     *
     * @return Builder<self>
     */
    public static function heldInside(Period $period, ?User $holder = null): Builder
    {
        return $period->applyTo(static::query()->held($period), 'date')
            ->when($holder, fn (Builder $query): Builder => $query->where('holder_id', $holder->id));
    }

    /**
     * Whether this payment's money is still held on the one who recorded it.
     */
    public function isHeld(): bool
    {
        return $this->holder_id !== null && $this->transferInvoice === null;
    }

    /**
     * Whether this payment's held money was moved to the accountant by a transfer that is not deleted.
     */
    public function wasTransferred(): bool
    {
        return $this->holder_id !== null && $this->transferInvoice()->exists();
    }

    /**
     * The user who recorded this payment.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The shares of this payment on the customer's postpaid orders.
     *
     * @return HasMany<CustomerPaymentOrder, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerPaymentOrder::class);
    }

    /**
     * What the customer owed just before this payment, read the same way as the account statement: the customer's postpaid orders
     * up to this payment's date, orders of the same date included, minus the payments before it. On the same date, payments
     * follow the order they were recorded in. Deleted orders and deleted payments are not counted.
     */
    public function balanceBefore(): float
    {
        $date = $this->date->toDateString();

        $owed = (float) Order::query()
            ->where('customer_id', $this->customer_id)
            ->where('payment_type', OrderPaymentType::Postpaid)
            ->whereDate('date', '<=', $date)
            ->sum('total_amount');

        $paid = (float) static::query()
            ->where('customer_id', $this->customer_id)
            ->where(fn (Builder $query): Builder => $query
                ->whereDate('date', '<', $date)
                ->orWhere(fn (Builder $query): Builder => $query->whereDate('date', $date)->where($this->getKeyName(), '<', $this->getKey())))
            ->sum('amount');

        return $owed - $paid;
    }

    /**
     * What the customer still owed right after this payment.
     */
    public function balanceAfter(): float
    {
        return $this->balanceBefore() - (float) $this->amount;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'is_down_payment' => 'boolean',
            'date' => 'date',
        ];
    }
}

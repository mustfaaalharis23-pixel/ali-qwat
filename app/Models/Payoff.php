<?php

namespace App\Models;

use App\Invoices\YuanBox;
use App\Metrics\Period;
use Database\Factories\PayoffFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Fillable(['invoice_id', 'amount', 'date', 'image', 'is_initial_payment'])]
class Payoff extends BaseModel
{
    /** @use HasFactory<PayoffFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Set only while the invoice of this initial payment deletes it, the one way an initial payment is ever deleted.
     */
    protected bool $goesWithItsInvoice = false;

    /**
     * Set only while part of this payoff moves between an invoice and a part split off it, the one way an initial payment is ever changed.
     */
    protected bool $movesToASplitInvoice = false;

    /**
     * Set only while this payoff's cost is given to it: when part of a payoff moves to a split invoice, its cost moves with it.
     */
    protected bool $costIsGiven = false;

    /**
     * Before every save, wherever it is saved from, the payoff must fit its invoice, and an initial payment is never changed.
     * An initial payment is never deleted on its own, only with its invoice.
     * A payoff's yuan come out of the yuan box, and it keeps what they cost in dollars at the box's average (see YuanBox).
     * Saving, deleting, or restoring a payoff recalculates its invoice's paid amount and remaining.
     */
    protected static function booted(): void
    {
        static::saving(function (Payoff $payoff): void {
            $payoff->ensureInitialPaymentIsNotChanged();
            $payoff->ensureFitsItsInvoice();
            $payoff->applyCost();
        });

        static::deleting(function (Payoff $payoff): void {
            $payoff->ensureInitialPaymentGoesOnlyWithItsInvoice();
        });

        static::saved(function (Payoff $payoff): void {
            $payoff->recalculateInvoice();
        });

        static::deleted(function (Payoff $payoff): void {
            $payoff->recalculateInvoice();
        });
    }

    /**
     * Deletes this initial payment together with its invoice. The invoice calls it after it is deleted.
     */
    public function deleteWithItsInvoice(): void
    {
        $this->goesWithItsInvoice = true;

        try {
            $this->delete();
        } finally {
            $this->goesWithItsInvoice = false;
        }
    }

    /**
     * Moves the given amount of this payoff between an invoice and a part split off it: to the part when the invoice is split,
     * or back to the original when the part is merged back. The same payment, with its date, image, and initial payment flag,
     * is created on the other invoice for that amount, and this payoff keeps the rest. Its cost moves with its yuan, by their share,
     * so the yuan box does not move.
     * When the whole payoff moves, it is removed for good, so restoring its invoice never brings it back.
     * An initial payment is moved this way too, because it is still what was paid when the invoice was created.
     */
    public function moveToSplitInvoice(Invoice $invoice, float $amount): Payoff
    {
        $movesWhole = (float) $this->amount - $amount < 0.0001;
        $movedCost = $movesWhole ? (float) $this->cost_usd : round((float) $this->cost_usd * $amount / (float) $this->amount, 2);

        $moved = new static([
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'date' => $this->date,
            'image' => $this->image,
            'is_initial_payment' => $this->is_initial_payment,
        ]);
        $moved->cost_usd = $movedCost;
        $moved->costIsGiven = true;
        $moved->save();
        $moved->costIsGiven = false;

        $this->movesToASplitInvoice = true;

        try {
            if ($movesWhole) {
                $this->forceDelete();
            } else {
                $this->amount = (float) $this->amount - $amount;
                $this->cost_usd = round((float) $this->cost_usd - $movedCost, 2);
                $this->save();
            }
        } finally {
            $this->movesToASplitInvoice = false;
        }

        return $moved;
    }

    /**
     * What was paid to the suppliers in dollars inside the period: each payoff, on its own date, at its invoice's own exchange rate.
     * A payoff of an invoice without a rate cannot be turned into dollars, so it adds nothing.
     */
    public static function paidInDollars(Period $period): float
    {
        return (float) static::paidInDollarsQuery($period)->value('paid');
    }

    /**
     * The query of paidInDollars(), giving its one sum as "paid", so another query can read it as a part of its own.
     *
     * @return Builder<self>
     */
    public static function paidInDollarsQuery(Period $period): Builder
    {
        return $period->applyTo(static::query(), 'payoffs.date')
            ->join('invoices', 'invoices.id', '=', 'payoffs.invoice_id')
            ->selectRaw('COALESCE(SUM(COALESCE(payoffs.amount / NULLIF(invoices.exchange_rate, 0), 0)), 0) as paid');
    }

    /**
     * The exchange difference of the payoffs inside the period, each on its own date: the debt they paid, at their invoice's own
     * rate, minus what their yuan cost. Above zero, the yuan were bought cheaper than the invoice's rate; below zero, dearer.
     * This is the only definition of the exchange difference of the supplier payments.
     */
    public static function exchangeDifference(Period $period): float
    {
        return round((float) $period->applyTo(static::query(), 'payoffs.date')
            ->join('invoices', 'invoices.id', '=', 'payoffs.invoice_id')
            ->sum(DB::raw('COALESCE(payoffs.amount / NULLIF(invoices.exchange_rate, 0), 0) - payoffs.cost_usd')), 2);
    }

    /**
     * The invoice this payoff pays.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * A payoff stays on the invoice it was created for, the invoice must not be deleted, it must be a purchase invoice,
     * the payoff amount must be more than zero, and the invoice's payoffs cannot add up to more than its amount.
     *
     * @throws ValidationException
     */
    protected function ensureFitsItsInvoice(): void
    {
        if ($this->exists && $this->isDirty('invoice_id')) {
            throw ValidationException::withMessages([
                'invoice_id' => __('invoices.validation.payoff_invoice_cannot_change'),
            ]);
        }

        $invoice = Invoice::withTrashed()->findOrFail($this->invoice_id);

        if ($invoice->trashed()) {
            throw ValidationException::withMessages([
                'invoice_id' => __('invoices.validation.payoff_on_deleted_invoice'),
            ]);
        }

        if (! $invoice->isPurchase()) {
            throw ValidationException::withMessages([
                'invoice_id' => __('invoices.validation.payoff_needs_purchase_invoice'),
            ]);
        }

        if ((float) $this->amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('invoices.validation.payoff_amount_must_be_positive'),
            ]);
        }

        $otherPayoffs = (float) Payoff::query()
            ->where('invoice_id', $invoice->id)
            ->when($this->exists, fn ($query) => $query->whereKeyNot($this->getKey()))
            ->sum('amount');

        if ($otherPayoffs + (float) $this->amount > (float) $invoice->amount + 0.0001) {
            throw ValidationException::withMessages([
                'amount' => __('invoices.validation.payoffs_exceed_amount'),
            ]);
        }
    }

    /**
     * The initial payment is what was paid when the invoice was created, so once saved it is never changed:
     * not its amount, its date, its image, or its invoice, and a payoff never becomes or stops being an initial payment.
     * Restoring it with its invoice only brings it back, so that is allowed.
     *
     * @throws ValidationException
     */
    protected function ensureInitialPaymentIsNotChanged(): void
    {
        if (! $this->exists || $this->movesToASplitInvoice) {
            return;
        }

        $changesTheInitialPayment = $this->getOriginal('is_initial_payment')
            && $this->isDirty(['invoice_id', 'amount', 'date', 'image']);

        if ($changesTheInitialPayment || $this->isDirty('is_initial_payment')) {
            throw ValidationException::withMessages([
                'amount' => __('invoices.validation.initial_payment_cannot_change'),
            ]);
        }
    }

    /**
     * An initial payment is never deleted or force deleted on its own; it goes only with its invoice.
     *
     * @throws ValidationException
     */
    protected function ensureInitialPaymentGoesOnlyWithItsInvoice(): void
    {
        if ($this->is_initial_payment && ! $this->goesWithItsInvoice && ! $this->movesToASplitInvoice) {
            throw ValidationException::withMessages([
                'payoff' => __('invoices.validation.initial_payment_cannot_be_deleted'),
            ]);
        }
    }

    /**
     * A payoff keeps what its yuan cost in dollars (see YuanBox::costOf()): when it is created, when its amount changes, and when
     * it is restored, since its yuan leave the box again. A payoff moving to a split invoice carries its cost with it instead.
     */
    protected function applyCost(): void
    {
        if ($this->costIsGiven || $this->movesToASplitInvoice) {
            return;
        }

        $isRestored = $this->exists && $this->isDirty($this->getDeletedAtColumn()) && $this->{$this->getDeletedAtColumn()} === null;

        if ($this->exists && ! $isRestored && ! $this->isDirty('amount')) {
            return;
        }

        $this->cost_usd = (new YuanBox)->costOf($this, isAlreadyInTheBox: $this->exists && ! $isRestored);
    }

    /**
     * Recalculates the paid amount and remaining of this payoff's invoice.
     */
    protected function recalculateInvoice(): void
    {
        Invoice::withTrashed()->find($this->invoice_id)?->recalculateAmounts();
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
            'cost_usd' => 'float',
            'date' => 'date',
            'is_initial_payment' => 'boolean',
        ];
    }
}

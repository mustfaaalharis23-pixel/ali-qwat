<?php

namespace App\Invoices;

use App\Admin\Pages\FinancialDashboard;
use App\Enums\OrderPaymentType;
use App\Metrics\Period;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\SpecificDescription;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

class TransferCashierMoney
{
    /**
     * Moves all the money on a cashier to the accountant's box. The customers paid the cashier in dinars, the dinars were changed,
     * and the dollars they were changed into are what the accountant got. It saves one input invoice on the cashier, with no images,
     * that keeps the dinars and the rate they were changed at, with a line under the cash transfer description of what the sales
     * were worth in dollars, and, when the dollars are above or below that, a line under the exchange difference description
     * of the difference (below zero for a loss). So the cash sales box goes to zero and the accountant's box gets the dollars.
     * The money can be on any user who sold in cash, a cashier or not, so no money is forgotten on someone.
     * The actor needs both the transfer permission and invoice.create. The dollars must be more than zero, the user must
     * have dinars, and the rate they make must be one the market writes, so dinars typed as dollars are caught.
     * The money on the cashier is read and the invoice is saved while the cashier's row is locked, so two transfers at the same time
     * run one after the other and the second one sees the first. Either everything is saved or nothing is.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, User $cashier, float $dollarsReceived, CarbonInterface|string $date, ?string $notes = null): Invoice
    {
        Gate::forUser($actor)->authorize('transferCashierMoney', FinancialDashboard::class);
        Gate::forUser($actor)->authorize('create', Invoice::class);

        $dollarsReceived = round($dollarsReceived, 2);

        if ($dollarsReceived <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('invoices.validation.transfer_amount_must_be_positive'),
            ]);
        }

        $description = $this->description();
        $exchangeDescription = SpecificDescription::forExchangeDifference();

        if ($description === null || $exchangeDescription === null) {
            throw ValidationException::withMessages([
                'description' => __('invoices.validation.transfer_description_missing'),
            ]);
        }

        return DB::transaction(function () use ($actor, $cashier, $dollarsReceived, $date, $notes, $description, $exchangeDescription): Invoice {
            User::query()->whereKey($cashier->getKey())->lockForUpdate()->first();

            $dinars = $this->dinarsOn($cashier);

            if ($dinars <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('invoices.validation.transfer_nothing_on_cashier'),
                ]);
            }

            $rate = round($dinars / $dollarsReceived / 10, 2);

            if ($rate < Order::MIN_DINAR_RATE || $rate > Order::MAX_DINAR_RATE) {
                throw ValidationException::withMessages([
                    'amount' => __('invoices.validation.transfer_rate_out_of_the_market', [
                        'rate' => Number::format($rate, maxPrecision: 2),
                        'min' => Number::format(Order::MIN_DINAR_RATE),
                        'max' => Number::format(Order::MAX_DINAR_RATE),
                    ]),
                ]);
            }

            $soldFor = $this->moneyOn($cashier);

            $invoice = new Invoice([
                'name' => "{$description->name} - {$cashier->name}",
                'type' => $description->generalDescription->type,
                'general_description_id' => $description->general_description_id,
                'user_id' => $actor->id,
                'cashier_id' => $cashier->id,
                'date' => $date,
                'dinar_rate' => $rate,
                'images' => [],
                'notes' => $notes,
            ]);
            $invoice->forceFill(['amount_iqd' => $dinars])->save();

            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'specific_description_id' => $description->id,
                'price' => $soldFor,
            ]);

            $difference = round($dollarsReceived - $soldFor, 2);

            if (abs($difference) >= 0.005) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'specific_description_id' => $exchangeDescription->id,
                    'price' => $difference,
                ]);
            }

            return $invoice;
        });
    }

    /**
     * The users the transfer card lists, by name: every cashier, and anyone else who holds dinars from a cash sale, such as
     * a manager who sold in cash without the cashier flag. Anyone who holds money is on it, so no money is forgotten on someone.
     *
     * @return Collection<int, User>
     */
    public function holders(): Collection
    {
        $sellers = Order::query()->where('payment_type', OrderPaymentType::Cash)->distinct()->pluck('cashier_id');

        return User::query()
            ->where(fn (Builder $query): Builder => $query->where('is_cashier', true)->orWhereIn('id', $sellers))
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $user->is_cashier || $this->dinarsOn($user) > 0)
            ->values();
    }

    /**
     * The specific description a transfer is saved under, from SpecificDescription::forTransfer() with cash.
     */
    public function description(): ?SpecificDescription
    {
        return SpecificDescription::forTransfer(OrderPaymentType::Cash);
    }

    /**
     * What the money on the cashier was sold for, in dollars: the cashier's cash sales minus the cash transferred, of every date.
     */
    public function moneyOn(User $cashier): float
    {
        return Order::boxBalance(OrderPaymentType::Cash, new Period(null, null), $cashier);
    }

    /**
     * The dinars on the cashier now: the cashier's cash sales in dinars minus the dinars of the transfers not deleted.
     */
    public function dinarsOn(User $cashier): float
    {
        $transferred = (float) Invoice::query()
            ->where('cashier_id', $cashier->id)
            ->whereHas('items', fn (Builder $lines): Builder => $lines
                ->whereHas('specificDescription', fn (Builder $description): Builder => $description
                    ->withTrashed()
                    ->where('transfer_type', OrderPaymentType::Cash)))
            ->sum('amount_iqd');

        return round(Order::cashSalesInDinars($cashier) - $transferred);
    }
}

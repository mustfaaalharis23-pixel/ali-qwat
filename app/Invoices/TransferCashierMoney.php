<?php

namespace App\Invoices;

use App\Admin\Pages\FinancialDashboard;
use App\Enums\OrderPaymentType;
use App\Metrics\Period;
use App\Models\CustomerPayment;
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
     * Moves all the money on a cashier to the accountant's box, in one input invoice on the cashier, with no images:
     * - the dinars of the cash sales: the customers paid the cashier in dinars, the dinars were changed, and the dollars they were
     *   changed into are what the accountant got. The invoice keeps the dinars and the rate they were changed at, with a line under
     *   the cash transfer description of what the sales were worth in dollars, and, when the dollars are above or below that,
     *   a line under the exchange difference description of the difference (below zero for a loss). So the cash sales box goes to zero.
     * - the dollars of the payments held on the cashier, as they are, with no exchange: one line of them under the postpaid transfer
     *   description, and each of those payments keeps the transfer that moved it.
     * The money can be on any user who sold in cash or took a payment, a cashier or not, so no money is forgotten on someone.
     * The actor needs both the transfer permission and invoice.create. Something must be on the user. When dinars are on them, the dollars
     * they were changed into must be more than zero and make a rate the market writes, so dinars typed as dollars are caught;
     * with only held dollars nothing has to be typed.
     * The money on the cashier is read and the invoice is saved while the cashier's row is locked, so two transfers at the same time
     * run one after the other and the second one sees the first. Either everything is saved or nothing is.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, User $cashier, ?float $dollarsReceived, CarbonInterface|string $date, ?string $notes = null): Invoice
    {
        Gate::forUser($actor)->authorize('transferCashierMoney', FinancialDashboard::class);
        Gate::forUser($actor)->authorize('create', Invoice::class);

        return DB::transaction(function () use ($actor, $cashier, $dollarsReceived, $date, $notes): Invoice {
            User::query()->whereKey($cashier->getKey())->lockForUpdate()->first();

            $dinars = $this->dinarsOn($cashier);
            $held = $this->heldPaymentsOf($cashier);
            $dollars = round((float) $held->sum('amount'), 2);

            if ($dinars <= 0 && $dollars <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('invoices.validation.transfer_nothing_on_cashier'),
                ]);
            }

            $exchange = $dinars > 0 ? $this->exchange($dinars, $dollarsReceived) : null;
            $description = $dinars > 0 ? $this->description() : SpecificDescription::forTransfer(OrderPaymentType::Postpaid);

            if ($description === null) {
                throw ValidationException::withMessages([
                    'description' => __('invoices.validation.transfer_description_missing'),
                ]);
            }

            $invoice = new Invoice([
                'name' => "{$description->name} - {$cashier->name}",
                'type' => $description->generalDescription->type,
                'general_description_id' => $description->general_description_id,
                'user_id' => $actor->id,
                'cashier_id' => $cashier->id,
                'date' => $date,
                'dinar_rate' => $exchange['rate'] ?? null,
                'images' => [],
                'notes' => $notes,
            ]);

            if ($exchange !== null) {
                $invoice->forceFill(['amount_iqd' => $dinars]);
            }

            $invoice->save();

            if ($exchange !== null) {
                $this->saveTheExchange($invoice, $cashier, $description, $exchange['received']);
            }

            if ($dollars > 0) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'specific_description_id' => SpecificDescription::forTransfer(OrderPaymentType::Postpaid)?->id
                        ?? throw ValidationException::withMessages(['description' => __('invoices.validation.transfer_description_missing')]),
                    'price' => $dollars,
                ]);

                CustomerPayment::query()->whereKey($held->modelKeys())->update(['transfer_invoice_id' => $invoice->id]);
            }

            return $invoice;
        });
    }

    /**
     * The dollars the dinars were changed into and the rate they make, once they are checked: more than zero, and a rate the market writes.
     *
     * @return array{received: float, rate: float}
     *
     * @throws ValidationException
     */
    private function exchange(float $dinars, ?float $dollarsReceived): array
    {
        $received = round((float) $dollarsReceived, 2);

        if ($received <= 0) {
            throw ValidationException::withMessages([
                'dollars' => __('invoices.validation.transfer_amount_must_be_positive'),
            ]);
        }

        $rate = round($dinars / $received / 10, 2);

        if ($rate < Order::MIN_DINAR_RATE || $rate > Order::MAX_DINAR_RATE) {
            throw ValidationException::withMessages([
                'dollars' => __('invoices.validation.transfer_rate_out_of_the_market', [
                    'rate' => Number::format($rate, maxPrecision: 2),
                    'min' => Number::format(Order::MIN_DINAR_RATE),
                    'max' => Number::format(Order::MAX_DINAR_RATE),
                ]),
            ]);
        }

        return ['received' => $received, 'rate' => $rate];
    }

    /**
     * The lines of the dinars: what the cash sales were worth in dollars under the cash transfer description, and the exchange
     * difference when the dollars received are above or below that.
     *
     * @throws ValidationException
     */
    private function saveTheExchange(Invoice $invoice, User $cashier, SpecificDescription $description, float $received): void
    {
        $exchangeDescription = SpecificDescription::forExchangeDifference()
            ?? throw ValidationException::withMessages(['description' => __('invoices.validation.transfer_description_missing')]);
        $soldFor = $this->moneyOn($cashier);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'specific_description_id' => $description->id,
            'price' => $soldFor,
        ]);

        $difference = round($received - $soldFor, 2);

        if (abs($difference) >= 0.005) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'specific_description_id' => $exchangeDescription->id,
                'price' => $difference,
            ]);
        }
    }

    /**
     * The users the transfer card lists, by name: every cashier, and anyone else who holds dinars from a cash sale or dollars of
     * a payment, such as a manager who sold in cash or took a payment without the cashier flag. Anyone who holds money is on it,
     * so no money is forgotten on someone.
     *
     * @return Collection<int, User>
     */
    public function holders(): Collection
    {
        $sellers = Order::query()->where('payment_type', OrderPaymentType::Cash)->distinct()->pluck('cashier_id');
        $takers = CustomerPayment::query()->held()->distinct()->pluck('holder_id');

        return User::query()
            ->where(fn (Builder $query): Builder => $query->where('is_cashier', true)->orWhereIn('id', $sellers)->orWhereIn('id', $takers))
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $user->is_cashier || $this->dinarsOn($user) > 0 || $this->dollarsOn($user) > 0)
            ->values();
    }

    /**
     * The dollars of the payments held on the user now: what they took from the customers and did not transfer yet.
     */
    public function dollarsOn(User $holder): float
    {
        return CustomerPayment::heldBalance(new Period(null, null), $holder);
    }

    /**
     * What the dollars held on the user are: the payments and the down payments, each with their money and how many they are.
     *
     * @return array{payments: array{amount: float, count: int}, down_payments: array{amount: float, count: int}}
     */
    public function heldBreakdownOf(User $holder): array
    {
        $held = $this->heldPaymentsOf($holder);
        $side = fn (bool $downPayments): array => [
            'amount' => round((float) $held->where('is_down_payment', $downPayments)->sum('amount'), 2),
            'count' => $held->where('is_down_payment', $downPayments)->count(),
        ];

        return ['payments' => $side(false), 'down_payments' => $side(true)];
    }

    /**
     * The payments whose money is held on the user now.
     *
     * @return Collection<int, CustomerPayment>
     */
    private function heldPaymentsOf(User $holder): Collection
    {
        return CustomerPayment::query()->held()->where('holder_id', $holder->id)->get(['id', 'amount', 'is_down_payment']);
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

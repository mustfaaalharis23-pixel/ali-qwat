<?php

namespace App\Invoices;

use App\Metrics\Currency;
use App\Metrics\FormattedValue;
use App\Models\Invoice;
use App\Models\Payoff;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DistributeSupplierPayoff
{
    /**
     * Splits one amount into payoffs on the supplier's purchase invoices that have a remaining, from the oldest to the newest.
     * Each invoice gets up to its remaining. The amount must be more than zero, not more than the supplier's whole debt,
     * and not more than the yuan the yuan box holds, and either every payoff is saved or none is.
     *
     * @return Collection<int, Payoff>
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, Supplier $supplier, float $amount, CarbonInterface|string $date): Collection
    {
        Gate::forUser($actor)->authorize('create', Payoff::class);

        $invoices = $this->openInvoices($supplier);
        $debt = (float) $invoices->sum('remaining');

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('invoices.validation.payoff_amount_must_be_positive'),
            ]);
        }

        if ($amount > $debt + 0.0001) {
            $formattedDebt = FormattedValue::of($debt, Currency::ChineseYuan);

            throw ValidationException::withMessages([
                'amount' => __('invoices.validation.payoff_exceeds_supplier_debt', ['debt' => "{$formattedDebt->number} {$formattedDebt->currency}"]),
            ]);
        }

        (new YuanBox)->ensureCovers($amount);

        return DB::transaction(function () use ($invoices, $amount, $date): Collection {
            $payoffs = new Collection;
            $left = $amount;

            foreach ($invoices as $invoice) {
                if ($left <= 0.0001) {
                    break;
                }

                $share = min($left, (float) $invoice->remaining);

                $payoffs->push(Payoff::create([
                    'invoice_id' => $invoice->id,
                    'amount' => $share,
                    'date' => $date,
                ]));

                $left -= $share;
            }

            return $payoffs;
        });
    }

    /**
     * The whole remaining debt of the supplier, from Supplier::totalDebt().
     */
    public function debtOf(Supplier $supplier): float
    {
        return $supplier->totalDebt();
    }

    /**
     * The supplier's purchase invoices that have a remaining, from the oldest date to the newest. Deleted invoices are not included.
     *
     * @return Collection<int, Invoice>
     */
    private function openInvoices(Supplier $supplier): Collection
    {
        return Invoice::query()
            ->debts()
            ->where('supplier_id', $supplier->id)
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }
}

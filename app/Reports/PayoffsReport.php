<?php

namespace App\Reports;

use App\Metrics\Currency;
use App\Metrics\Period;
use App\Models\Invoice;
use App\Models\Payoff;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * The payoffs report: every payoff to the suppliers inside the period, one row each, from the oldest day to the newest: its day,
 * its supplier, the purchase invoice it paid, and its yuan, and under the table their total and how many they are.
 * These are the yuan that went out of the yuan box. Deleted payoffs are not counted.
 */
class PayoffsReport extends Report
{
    public static function uriKey(): string
    {
        return 'payoffs';
    }

    public static function label(): string
    {
        return __('filament/reports/payoffs.title');
    }

    public function columns(): array
    {
        return [
            $this->column('date', __('filament/reports/payoffs.columns.date')),
            $this->column('supplier', __('filament/reports/payoffs.columns.supplier')),
            $this->column('invoice', __('filament/reports/payoffs.columns.invoice')),
            $this->column('amount', __('filament/reports/payoffs.columns.amount')),
        ];
    }

    /**
     * The day is shown as day/month/year. Each row links to its purchase invoice for a user who may open invoices.
     */
    public function rows(Period $period): array
    {
        $payoffs = $period->applyTo(Payoff::query(), 'payoffs.date')
            ->join('invoices', 'invoices.id', '=', 'payoffs.invoice_id')
            ->orderBy('payoffs.date')
            ->orderBy('payoffs.id')
            ->toBase()
            ->get(['payoffs.id', 'payoffs.date', 'payoffs.amount', 'invoices.id as invoice_id', 'invoices.name as invoice', 'invoices.supplier_id']);

        $suppliers = Supplier::withTrashed()->whereIn('id', $payoffs->pluck('supplier_id'))->pluck('name_ar', 'id');
        $canOpenInvoices = Gate::allows('viewAny', Invoice::class);

        return $payoffs
            ->map(fn (object $payoff): array => [
                'id' => (int) $payoff->id,
                'date' => CarbonImmutable::parse($payoff->date)->format('d/m/Y'),
                'supplier' => $suppliers[$payoff->supplier_id] ?? null,
                'invoice' => $payoff->invoice,
                'amount' => (float) $payoff->amount,
                'invoice_path' => $canOpenInvoices ? "/purchase-invoices/{$payoff->invoice_id}" : null,
            ])
            ->all();
    }

    /**
     * The yuan paid inside the period, and how many payoffs paid them.
     */
    public function totals(array $rows): array
    {
        return [
            [
                'label' => __('filament/reports/payoffs.totals.amount'),
                'value' => (float) collect($rows)->sum('amount'),
                'color' => 'danger',
                'currency' => Currency::ChineseYuan,
            ],
            [
                'label' => __('filament/reports/payoffs.totals.count'),
                'value' => count($rows),
                'color' => 'primary',
            ],
        ];
    }
}

<?php

namespace App\Metrics\Cards;

use App\Enums\InvoiceType;
use App\Metrics\Calculation;
use App\Metrics\Calculations\AccountantBalance;
use App\Metrics\Currency;
use App\Metrics\HasSources;
use App\Metrics\MetricRange;
use App\Metrics\SourcesPayload;
use App\Models\Invoice;
use Illuminate\Support\Collection;

/**
 * The accountant's box in US dollars. It has only one range, all, so no range list is shown.
 * Clicked, it shows where its number comes from: what came in and what went out, by description (see Invoice::accountantBalanceSources()).
 */
class AccountantBalanceMetric extends ValueMetric implements HasSources
{
    protected function label(): string
    {
        return __('metrics.cards.accountant_balance');
    }

    protected function explanation(): string
    {
        return __('metrics.cards_info.accountant_balance.explanation');
    }

    protected function example(): string
    {
        return __('metrics.cards_info.accountant_balance.example');
    }

    protected function calculation(): Calculation
    {
        return new AccountantBalance;
    }

    protected function ranges(): array
    {
        return [MetricRange::All];
    }

    protected function defaultRange(): MetricRange
    {
        return MetricRange::All;
    }

    protected function currency(): ?Currency
    {
        return Currency::UsDollar;
    }

    /**
     * The input side and the output side of the box, each grouped by the general description and then the specific description,
     * with a sentence naming the largest line of each. The input total minus the output total is the box.
     */
    public function sources(): array
    {
        $payload = new SourcesPayload(Currency::UsDollar);
        $lines = collect(Invoice::accountantBalanceSources($this->selectedRange()->period()));
        $input = $lines->where('type', InvoiceType::Input);
        $output = $lines->where('type', InvoiceType::Output);
        $total = (float) $input->sum('amount') - (float) $output->sum('amount');
        $sentence = fn (string $key, Collection $side): string => __("metrics.sources.summary.{$key}", [
            'amount' => $payload->moneyWithSymbol((float) $side->sum('amount')),
            'name' => $payload->largest($side)['line'],
            'share' => $payload->share($payload->largest($side)['amount'], (float) $side->sum('amount')),
        ]);

        return [
            'label' => $this->label(),
            'currency' => $payload->symbol(),
            'total' => $payload->money($total),
            'summary' => $lines->isEmpty() ? __('metrics.sources.empty') : collect([
                $input->isEmpty() ? null : $sentence('input', $input),
                $output->isEmpty() ? null : $sentence('output', $output),
                __('metrics.sources.summary.total', ['amount' => $payload->moneyWithSymbol($total)]),
            ])->filter()->implode(' '),
            'note' => __('metrics.sources.accountant_balance_note'),
            'sides' => [
                $payload->side(InvoiceType::Input, __('metrics.sources.sides.input'), __('metrics.sources.invoices'), $input),
                $payload->side(InvoiceType::Output, __('metrics.sources.sides.output'), __('metrics.sources.invoices'), $output),
            ],
        ];
    }

    /**
     * The invoices behind one line of the box: its general description and its specific description. Each opens its general invoice.
     */
    public function sourceRows(int $groupId, int $lineId): array
    {
        $payload = new SourcesPayload(Currency::UsDollar);
        $invoices = collect(Invoice::accountantBalanceSourceInvoices($this->selectedRange()->period(), $groupId, $lineId));

        return [
            'total' => $payload->money((float) $invoices->sum('amount')),
            'rows' => $invoices
                ->map(fn (array $invoice): array => [
                    ...$invoice,
                    'reference' => "#{$invoice['id']}",
                    'amount' => $payload->money($invoice['amount']),
                    'path' => "/general-invoices/{$invoice['id']}",
                ])
                ->all(),
        ];
    }
}

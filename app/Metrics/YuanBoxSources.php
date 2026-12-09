<?php

namespace App\Metrics;

use App\Enums\InvoiceType;
use App\Invoices\YuanBox;
use Carbon\CarbonImmutable;

/**
 * Where the yuan box's number comes from (see YuanBox::sources()): the transfers to China that brought its yuan, which open to the
 * transfers themselves, and the payoffs by supplier, whose details are in the payoffs report.
 */
class YuanBoxSources implements HasSources
{
    public function __construct(private YuanBox $box = new YuanBox) {}

    public function sources(): array
    {
        $payload = new SourcesPayload(Currency::ChineseYuan);
        $lines = collect($this->box->sources());
        $input = $lines->where('type', InvoiceType::Input);
        $output = $lines->where('type', InvoiceType::Output);
        $total = (float) $input->sum('amount') - (float) $output->sum('amount');
        $largestPayee = $payload->largest($output);
        $report = '/reports/payoffs?'.http_build_query(['from' => $this->box->firstPayoffDate() ?? CarbonImmutable::today()->toDateString(), 'to' => CarbonImmutable::today()->toDateString()]);

        return [
            'label' => __('metrics.cards.yuan_box'),
            'currency' => $payload->symbol(),
            'total' => $payload->money($total),
            'summary' => $lines->isEmpty() ? __('metrics.sources.empty') : collect([
                $input->isEmpty() ? null : __('metrics.sources.yuan_summary.input', ['amount' => $payload->moneyWithSymbol((float) $input->sum('amount')), 'count' => $input->sum('count')]),
                $largestPayee === null ? null : __('metrics.sources.yuan_summary.output', [
                    'amount' => $payload->moneyWithSymbol((float) $output->sum('amount')),
                    'name' => $largestPayee['line'],
                    'share' => $payload->share($largestPayee['amount'], (float) $output->sum('amount')),
                ]),
                __('metrics.sources.summary.total', ['amount' => $payload->moneyWithSymbol($total)]),
            ])->filter()->implode(' '),
            'note' => null,
            'sides' => [
                $payload->side(InvoiceType::Input, __('metrics.sources.sides.input'), __('metrics.sources.transfers'), $input),
                $payload->side(InvoiceType::Output, __('metrics.sources.sides.output'), __('metrics.sources.payoffs'), $output, opens: false, link: [
                    'label' => __('metrics.sources.payoffs_report'),
                    'path' => $report,
                ]),
            ],
        ];
    }

    /**
     * The transfers to China under one description; its group and its line are both the description.
     */
    public function sourceRows(int $groupId, int $lineId): array
    {
        $payload = new SourcesPayload(Currency::ChineseYuan);
        $transfers = collect($this->box->transfers($groupId));

        return [
            'total' => $payload->money((float) $transfers->sum('amount')),
            'rows' => $transfers
                ->map(fn (array $transfer): array => [
                    ...$transfer,
                    'reference' => "#{$transfer['id']}",
                    'amount' => $payload->money($transfer['amount']),
                    'path' => "/general-invoices/{$transfer['id']}",
                ])
                ->all(),
        ];
    }
}

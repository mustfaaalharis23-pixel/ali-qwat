<?php

namespace App\Metrics;

use App\Enums\InvoiceType;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Builds what a HasSources gives, in one currency: the sides of the number grouped and sorted from the largest amount, their
 * shares, and the amounts written as the cards write them. A line is one amount under a group and a line of its own:
 * array{group_id: int, group: string, line_id: int, line: string, amount: float, count: int}.
 */
readonly class SourcesPayload
{
    public function __construct(private Currency $currency) {}

    /**
     * One side of the number: what came in (input) or what went out (output), with its lines under their groups.
     * A side whose groups do not open is only shown; its details are on the page it links to.
     *
     * @param  Collection<int, array{group_id: int, group: string, line_id: int, line: string, amount: float, count: int}>  $lines
     * @param  array{label: string, path: string}|null  $link
     * @return array{type: string, label: string, total: string, raw: float, count_label: string, link: array{label: string, path: string}|null, groups: list<array{id: int, name: string, amount: string, raw: float, count: int, opens: bool, lines: list<array{id: int, name: string, amount: string, raw: float, count: int}>}>}
     */
    public function side(InvoiceType $type, string $label, string $countLabel, Collection $lines, bool $opens = true, ?array $link = null): array
    {
        $total = (float) $lines->sum('amount');

        return [
            'type' => $type->value,
            'label' => $label,
            'total' => $this->money($total),
            'raw' => $total,
            'count_label' => $countLabel,
            'link' => $link,
            'groups' => $lines
                ->groupBy('group_id')
                ->sortByDesc(fn (Collection $group): float => $group->sum('amount'))
                ->map(fn (Collection $group): array => [
                    'id' => $group->first()['group_id'],
                    'name' => $group->first()['group'],
                    'amount' => $this->money((float) $group->sum('amount')),
                    'raw' => (float) $group->sum('amount'),
                    'count' => (int) $group->sum('count'),
                    'opens' => $opens,
                    'lines' => $group
                        ->sortByDesc('amount')
                        ->map(fn (array $line): array => [
                            'id' => $line['line_id'],
                            'name' => $line['line'],
                            'amount' => $this->money($line['amount']),
                            'raw' => $line['amount'],
                            'count' => $line['count'],
                        ])
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * The largest line of these lines, the one a sentence names.
     *
     * @param  Collection<int, array{group_id: int, group: string, line_id: int, line: string, amount: float, count: int}>  $lines
     * @return array{group_id: int, group: string, line_id: int, line: string, amount: float, count: int}|null
     */
    public function largest(Collection $lines): ?array
    {
        return $lines->sortByDesc('amount')->first();
    }

    /**
     * The part's share of the whole as a percent, such as 63%.
     */
    public function share(float $part, float $whole): string
    {
        return $whole > 0 ? Number::percentage(max(0, min(100, $part / $whole * 100))) : '—';
    }

    /**
     * An amount as the card writes its number, without the currency symbol.
     */
    public function money(float $amount): string
    {
        return FormattedValue::of($amount, $this->currency)->number;
    }

    /**
     * An amount with its currency symbol, for a sentence.
     */
    public function moneyWithSymbol(float $amount): string
    {
        $value = FormattedValue::of($amount, $this->currency);

        return trim("{$value->number} {$value->currency}");
    }

    /**
     * The currency symbol of the amounts.
     */
    public function symbol(): string
    {
        return $this->currency->symbol();
    }
}

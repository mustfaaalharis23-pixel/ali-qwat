<?php

namespace App\Invoices;

use App\Models\Audit;
use App\Models\Invoice;

/**
 * Every change of a purchase invoice's yuan rate, read from the invoice's audits: the rate it was made at, then each saved change
 * with who made it and when, and how many times the rate went up and down. A save that leaves the rate as it was is not a change.
 */
class ExchangeRateHistory
{
    /**
     * @return array{changes: list<array{rate: ?float, previous: ?float, at: ?string, user: ?string}>, ups: int, downs: int}
     */
    public function handle(Invoice $invoice): array
    {
        $changes = Audit::query()
            ->with('causer')
            ->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->id)
            ->where('event', 'updated')
            ->orderBy('id')
            ->get()
            ->map(function (Audit $audit): ?array {
                $old = $audit->attribute_changes?->get('old') ?? [];
                $new = $audit->attribute_changes?->get('attributes') ?? [];

                if (! array_key_exists('exchange_rate', $new) || ! $this->differ($old['exchange_rate'] ?? null, $new['exchange_rate'])) {
                    return null;
                }

                return [
                    'rate' => $this->rate($new['exchange_rate']),
                    'previous' => $this->rate($old['exchange_rate'] ?? null),
                    'at' => $audit->created_at?->toIso8601String(),
                    'user' => $audit->causer?->name,
                ];
            })
            ->filter()
            ->values();

        $start = [
            'rate' => $changes->isEmpty() ? $this->rate($invoice->exchange_rate) : $changes->first()['previous'],
            'previous' => null,
            'at' => $invoice->created_at?->toIso8601String(),
            'user' => $invoice->user?->name,
        ];

        $moves = $changes->filter(fn (array $change): bool => $change['previous'] !== null && $change['rate'] !== null);

        return [
            'changes' => [$start, ...$changes->all()],
            'ups' => $moves->filter(fn (array $change): bool => $change['rate'] > $change['previous'])->count(),
            'downs' => $moves->filter(fn (array $change): bool => $change['rate'] < $change['previous'])->count(),
        ];
    }

    private function differ(mixed $old, mixed $new): bool
    {
        if ($old === null || $new === null) {
            return $old !== $new;
        }

        return abs((float) $old - (float) $new) > 0.0000001;
    }

    private function rate(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}

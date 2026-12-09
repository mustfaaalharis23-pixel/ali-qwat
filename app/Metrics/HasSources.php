<?php

namespace App\Metrics;

/**
 * A box or a card that can show where its number comes from, opened from it: a sentence that tells it with the numbers of now,
 * then what came in and what went out, which open step by step down to the rows behind them (see SourcesPayload).
 */
interface HasSources
{
    /**
     * The amounts behind the number: its sides (what came in and what went out), each with its total and its groups, every group
     * with its lines. The totals of the sides make the number. A side may link to a page with more details, and a group that does
     * not open is only shown.
     *
     * @return array{label: string, currency: string, total: string, summary: string, note: ?string, sides: list<array{type: string, label: string, total: string, raw: float, count_label: string, link: array{label: string, path: string}|null, groups: list<array{id: int, name: string, amount: string, raw: float, count: int, opens: bool, lines: list<array{id: int, name: string, amount: string, raw: float, count: int}>}>}>}
     */
    public function sources(): array;

    /**
     * The rows behind one line of sources(), given by its group's id and its own id, the newest first, each with the page it opens.
     *
     * @return array{total: string, rows: list<array{id: int, name: string, reference: string, date: string, amount: string, path: string}>}
     */
    public function sourceRows(int $groupId, int $lineId): array;
}

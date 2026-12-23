import type { Filter, ListState, SortOption } from './DataTable';

type Translate = (key: string, replace?: Record<string, string | number>) => string;

/** The ranges a list counts its figures in, as the metric cards offer them; none chosen is all the time. */
const PERIODS = ['today', 'this_month', 'last_month', 'first_quarter', 'second_quarter', 'third_quarter', 'fourth_quarter', 'this_year', 'last_year'];

/** The period of a list (?filter[period]=): the range its figures are counted in, or the range its rows are dated in. */
export function periodFilter(t: Translate): Filter {
    return { key: 'period', label: t('admin/lists.period.all'), options: PERIODS.map((value) => ({ value, label: t(`metrics.ranges.${value}`) })) };
}

/** A ready sort from the largest down, labelled from the list's texts, such as the most sold first. */
export function largestFirst(t: Translate, list: string, column: string, label = column): SortOption {
    return { column, direction: 'desc', label: t(`admin/lists.${list}.sorts.${label}`) };
}

/**
 * Whether a figure column shows: while the list is sorted by it, or while a period is chosen, when every figure counted in the
 * period is worth reading.
 */
export const showsFigure =
    (...columns: string[]) =>
    (state: ListState): boolean =>
        columns.includes(state.sort) || Boolean(state.filters.period);

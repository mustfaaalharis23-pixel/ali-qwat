import { number } from '../../lib/format';
import { useT } from '../../lib/i18n';
import { Badge, Field, Tabs } from '../../components/ui';
import { PageHeader } from '../../components/PageHeader';
import { QueryError } from '../../pages/NotFound';
import { columnLabel, PeriodBar, ReportTable, TotalCards, useReport, useReportParams, type ReportPayload } from './shared';
import { ItemName, ProfitCell } from '../../components/ItemName';

interface ItemSalesRow {
    rank: number;
    item: string;
    image_url: string | null;
    quantity: number;
    packets: number | null;
    amount: number;
    /** The item's profit and its share of what it sold for after discount, for who may see the cost. */
    profit?: number;
    profit_margin_percentage?: number;
}

export function ItemSalesReportPage() {
    const t = useT();
    const { params, update } = useReportParams();
    const sort = params.get('sort') === 'amount' ? 'amount' : 'quantity';
    const query = { from: params.get('from'), to: params.get('to'), sort };
    const { data, error, isFetching } = useReport<ReportPayload<ItemSalesRow, { sort: string }>>('item-sales', query);

    if (error) return <QueryError error={error} />;

    const sorted = (column: 'quantity' | 'amount') => (sort === column ? 'font-semibold text-success' : '');

    return (
        <>
            <PageHeader title={data?.title ?? t('filament/reports/item_sales.title')} description={t('admin/reports.descriptions.item_sales')} />
            <PeriodBar from={data?.from} to={data?.to} fetching={isFetching} excelUrl={data?.excel_url} onFetch={(period) => update(period)}>
                <Field label={t('filament/reports/item_sales.sort.label')}>
                    {() => (
                        <Tabs
                            value={sort}
                            onChange={(value) => update({ sort: value })}
                            tabs={[
                                {
                                    value: 'quantity',
                                    label: t('filament/reports/item_sales.sort.quantity'),
                                },
                                {
                                    value: 'amount',
                                    label: t('filament/reports/item_sales.sort.amount'),
                                },
                            ]}
                        />
                    )}
                </Field>
            </PeriodBar>
            <ReportTable
                rows={data?.rows}
                loading={isFetching}
                rowKey={(row) => `${row.rank}-${row.item}`}
                columns={[
                    {
                        name: 'rank',
                        label: '#',
                        render: (row) => <Badge tone={row.rank <= 3 ? 'accent' : 'gray'}>{row.rank}</Badge>,
                    },
                    {
                        name: 'item',
                        label: columnLabel(data, 'item', t('filament/reports/item_sales.columns.item')),
                        render: (row) => <ItemName name={row.item} imageUrl={row.image_url} />,
                    },
                    {
                        name: 'quantity',
                        label: columnLabel(data, 'quantity', t('filament/reports/item_sales.columns.quantity')),
                        numeric: true,
                        className: sorted('quantity'),
                        render: (row) => number(row.quantity),
                    },
                    {
                        name: 'packets',
                        label: columnLabel(data, 'packets', t('filament/reports/item_sales.columns.packets')),
                        numeric: true,
                        className: 'text-muted',
                        render: (row) => number(row.packets),
                    },
                    {
                        name: 'amount',
                        label: columnLabel(data, 'amount', t('filament/reports/item_sales.columns.amount')),
                        numeric: true,
                        className: sorted('amount'),
                        render: (row) => number(row.amount),
                    },
                    ...(data?.columns.some((column) => column.name === 'profit')
                        ? [
                              {
                                  name: 'profit',
                                  label: columnLabel(data, 'profit', t('filament/reports/item_sales.columns.profit')),
                                  numeric: true,
                                  render: (row: ItemSalesRow) => <ProfitCell profit={row.profit} margin={row.profit_margin_percentage} />,
                              },
                          ]
                        : []),
                ]}
            />
            {data && <TotalCards totals={data.totals} className="mt-4" />}
        </>
    );
}

import { Link } from 'react-router';
import { number } from '../../lib/format';
import { useT } from '../../lib/i18n';
import { PageHeader } from '../../components/PageHeader';
import { QueryError } from '../../pages/NotFound';
import { columnLabel, PeriodBar, ReportTable, TotalCards, useReport, useReportParams, type ReportPayload } from './shared';

interface PayoffRow {
    id: number;
    date: string;
    supplier: string | null;
    invoice: string;
    amount: number;
    /** The purchase invoice it paid, for a user who may open invoices. */
    invoice_path: string | null;
}

/** Every payoff to the suppliers inside the chosen day or period, from the oldest to the newest, with their total. */
export function PayoffsReportPage() {
    const t = useT();
    const { params, update } = useReportParams();
    const query = { from: params.get('from'), to: params.get('to') };
    const { data, error, isFetching } = useReport<ReportPayload<PayoffRow>>('payoffs', query);

    if (error) return <QueryError error={error} />;

    return (
        <>
            <PageHeader title={data?.title ?? t('filament/reports/payoffs.title')} description={t('admin/reports.descriptions.payoffs')} />
            <PeriodBar from={data?.from} to={data?.to} fetching={isFetching} excelUrl={data?.excel_url} onFetch={(period) => update(period)} />
            <ReportTable
                rows={data?.rows}
                loading={isFetching}
                rowKey={(row) => row.id}
                columns={[
                    { name: 'date', label: columnLabel(data, 'date', t('filament/reports/payoffs.columns.date')), className: 'tabular-nums whitespace-nowrap' },
                    { name: 'supplier', label: columnLabel(data, 'supplier', t('filament/reports/payoffs.columns.supplier')), render: (row) => row.supplier ?? '—' },
                    {
                        name: 'invoice',
                        label: columnLabel(data, 'invoice', t('filament/reports/payoffs.columns.invoice')),
                        render: (row) =>
                            row.invoice_path ? (
                                <Link to={row.invoice_path} className="text-accent hover:underline">
                                    {row.invoice}
                                </Link>
                            ) : (
                                row.invoice
                            ),
                    },
                    {
                        name: 'amount',
                        label: columnLabel(data, 'amount', t('filament/reports/payoffs.columns.amount')),
                        numeric: true,
                        className: 'font-semibold text-danger',
                        render: (row) => number(row.amount),
                    },
                ]}
            />
            {data && <TotalCards totals={data.totals} className="mt-4" />}
        </>
    );
}

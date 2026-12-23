import { useState } from 'react';
import { useNavigate } from 'react-router';
import { Banknote, Check, Eye, FileText, Pencil, Plus } from 'lucide-react';
import { date, money, number } from '../../lib/format';
import { useT } from '../../lib/i18n';
import { Badge, ButtonLink } from '../../components/ui';
import { DataTable } from '../../components/DataTable';
import { PageHeader } from '../../components/PageHeader';
import { useRecordActions } from '../../components/RecordActions';
import { PayDebtModal } from './PayDebtModal';
import { EnumBadgeView, statementPath } from './shared';
import type { Customer } from './types';
import { useSalesAbilities } from './useSalesAbilities';
import { useBulkActions } from './BulkActions';
import { ProfitCell } from '../../components/ItemName';
import { largestFirst, periodFilter, showsFigure } from '../../components/listOptions';

/** The customers list (the panel's CustomersTable): each customer with its debt, searched by name, phone, or email. */
export function CustomersPage() {
    const t = useT();
    const navigate = useNavigate();
    const [paying, setPaying] = useState<Customer | null>(null);
    const actions = useRecordActions<Customer>('/customers', { label: (customer) => customer.name });
    const field = (name: string) => t(`filament/resources/customer.fields.${name}`);
    const abilities = useSalesAbilities();
    const list = (key: string, replace?: Record<string, string | number>) => t(`admin/lists.customers.${key}`, replace);
    const bulk = useBulkActions('/customers', { delete: abilities?.delete_customers, restore: abilities?.restore_customers, force_delete: abilities?.force_delete_customers });

    return (
        <>
            <PageHeader title={t('filament/resources/customer.plural_label')} />
            <DataTable<Customer>
                endpoint="/customers"
                trashed
                filters={[
                    {
                        key: 'payment_type',
                        label: field('payment_type'),
                        options: [
                            { value: 'cash', label: t('filament/resources/customer.payment_types.cash') },
                            { value: 'postpaid', label: t('filament/resources/customer.payment_types.postpaid') },
                        ],
                    },
                    {
                        key: 'is_invoice_by_invoice',
                        label: field('is_invoice_by_invoice'),
                        options: [
                            { value: '1', label: t('admin.actions.yes') },
                            { value: '0', label: t('admin.actions.no') },
                        ],
                    },
                    periodFilter(t),
                    {
                        key: 'debt',
                        label: list('filters.debt'),
                        options: [
                            { value: 'with', label: list('filters.with_debt') },
                            { value: 'without', label: list('filters.without_debt') },
                        ],
                    },
                    { key: 'late', label: list('filters.late'), options: [{ value: '1', label: list('filters.late_only') }] },
                    { key: 'inactive', label: list('filters.inactive'), options: [30, 60, 90].map((days) => ({ value: String(days), label: list('filters.days', { days }) })) },
                ]}
                sorts={[
                    largestFirst(t, 'customers', 'purchases_amount'),
                    ...(abilities?.see_cost ? [largestFirst(t, 'customers', 'purchases_profit')] : []),
                    largestFirst(t, 'customers', 'orders_count'),
                    largestFirst(t, 'customers', 'debt'),
                    largestFirst(t, 'customers', 'last_order_date'),
                ]}
                toolbar={(response) =>
                    (response?.can as { create?: boolean } | undefined)?.create && (
                        <ButtonLink to="/customers/create" variant="primary" size="sm" icon={<Plus className="size-4" />}>
                            {t('admin.actions.new')}
                        </ButtonLink>
                    )
                }
                rowHref={(customer) => `/customers/${customer.id}`}
                selectable={bulk.selectable}
                bulkActions={bulk.buttons}
                columns={[
                    { key: 'id', header: '#', sortable: true, className: 'w-16', cell: (customer) => <span className="text-muted tabular-nums">{customer.id}</span> },
                    {
                        key: 'name',
                        header: field('name'),
                        sortable: true,
                        cell: (customer) => (
                            <span className="inline-flex items-center gap-2 font-medium">
                                {customer.name}
                                {customer.deleted_at && <Badge tone="danger">{t('admin.actions.deleted')}</Badge>}
                            </span>
                        ),
                    },
                    { key: 'phone', header: field('phone'), sortable: true, cell: (customer) => <span dir="ltr">{customer.phone ?? '—'}</span> },
                    { key: 'email', header: field('email'), cell: (customer) => customer.email ?? '—' },
                    { key: 'payment_type', header: field('payment_type'), cell: (customer) => <EnumBadgeView value={customer.payment_type} /> },
                    {
                        key: 'is_invoice_by_invoice',
                        header: field('is_invoice_by_invoice'),
                        align: 'center',
                        cell: (customer) => (customer.is_invoice_by_invoice ? <Check className="mx-auto size-4 text-success" /> : <span className="text-faint">—</span>),
                    },
                    {
                        key: 'debt',
                        header: t('filament/resources/customer.widgets.totals.debt'),
                        sortable: true,
                        align: 'end',
                        cell: (customer) => <span className={customer.debt > 0 ? 'font-medium text-danger tabular-nums' : 'text-muted tabular-nums'}>{money(customer.debt)}</span>,
                    },
                    {
                        key: 'purchases_amount',
                        header: list('columns.purchases_amount'),
                        sortable: true,
                        align: 'end',
                        onlyWhen: showsFigure('purchases_amount'),
                        cell: (customer) => <span className="font-semibold whitespace-nowrap tabular-nums">{money(customer.purchases_amount)}</span>,
                    },
                    {
                        key: 'orders_count',
                        header: list('columns.orders_count'),
                        sortable: true,
                        align: 'end',
                        onlyWhen: showsFigure('orders_count'),
                        cell: (customer) => <span className="tabular-nums">{number(customer.orders_count)}</span>,
                    },
                    {
                        key: 'purchases_profit',
                        header: list('columns.purchases_profit'),
                        sortable: true,
                        align: 'end',
                        hidden: !abilities?.see_cost,
                        onlyWhen: showsFigure('purchases_profit'),
                        cell: (customer) => <ProfitCell profit={customer.purchases_profit} margin={customer.purchases_margin} asMoney />,
                    },
                    {
                        key: 'last_order_date',
                        header: list('columns.last_order_date'),
                        sortable: true,
                        onlyWhen: (state) => state.sort === 'last_order_date' || Boolean(state.filters.inactive),
                        cell: (customer) => (customer.last_order_date ? <span className="tabular-nums">{date(customer.last_order_date)}</span> : <span className="text-faint">{list('never')}</span>),
                    },
                ]}
                rowActions={(customer) => [
                    { label: t('filament/resources/customer.actions.pay_debt.label'), icon: <Banknote className="size-4" />, onSelect: () => setPaying(customer), hidden: !customer.can.pay },
                    { label: t('admin.actions.view'), icon: <Eye className="size-4" />, onSelect: () => navigate(`/customers/${customer.id}`) },
                    { label: t('filament/resources/customer.actions.statement'), icon: <FileText className="size-4" />, onSelect: () => navigate(statementPath(customer.id)) },
                    { label: t('admin.actions.edit'), icon: <Pencil className="size-4" />, onSelect: () => navigate(`/customers/${customer.id}/edit`), hidden: !customer.can.update },
                    ...actions.items(customer),
                ]}
            />
            {paying && <PayDebtModal customerId={paying.id} onClose={() => setPaying(null)} />}
            {actions.dialogs}
            {bulk.dialog}
        </>
    );
}

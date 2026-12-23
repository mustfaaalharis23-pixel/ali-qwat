import { useNavigate, useSearchParams } from 'react-router';
import { Eye, Pencil, Plus } from 'lucide-react';
import { date, money, number } from '../../lib/format';
import { useT } from '../../lib/i18n';
import { Badge, ButtonLink, DateInput } from '../../components/ui';
import { DataTable } from '../../components/DataTable';
import { PageHeader } from '../../components/PageHeader';
import { SearchSelect } from '../../components/SearchSelect';
import { useRecordActions } from '../../components/RecordActions';
import { EnumBadgeView } from './shared';
import { useSalesAbilities } from './useSalesAbilities';
import { useBulkActions } from './BulkActions';
import type { OrderRow } from './types';
import { Share } from '../../components/ItemName';
import { largestFirst } from '../../components/listOptions';

/** The orders list (the panel's OrdersTable): newest first, searched by the customer, filtered by the customer and the payment type. */
export function OrdersPage() {
    const t = useT();
    const navigate = useNavigate();
    const abilities = useSalesAbilities();
    const [params, setParams] = useSearchParams();
    const customerId = params.get('customer_id');
    const cashierId = params.get('cashier_id');
    const from = params.get('from') ?? '';
    const until = params.get('until') ?? '';
    const list = (key: string) => t(`admin/lists.orders.${key}`);
    const actions = useRecordActions<OrderRow & { id: number }>('/orders', { label: (order) => `#${order.id}` });
    const field = (name: string) => t(`filament/resources/order.fields.${name}`);
    const bulk = useBulkActions('/orders', { delete: abilities?.delete_orders });

    /** The customer, the cashier, and the dates are chosen in the toolbar and live in the address, so the list can be shared. */
    const setParam = (name: 'customer_id' | 'cashier_id' | 'from' | 'until') => (value: number | string | null) =>
        setParams((current) => {
            const next = new URLSearchParams(current);
            if (value) next.set(name, String(value));
            else next.delete(name);
            next.delete('page');
            return next;
        });
    const setCustomer = setParam('customer_id');

    return (
        <>
            <PageHeader title={t('filament/resources/order.plural_label')} />
            <DataTable<OrderRow>
                endpoint="/orders"
                trashed
                query={{ customer_id: customerId, cashier_id: cashierId, from: from || undefined, until: until || undefined }}
                defaultSort={{ column: 'date', direction: 'desc' }}
                filters={[
                    {
                        key: 'payment_type',
                        label: field('payment_type'),
                        options: [
                            { value: 'cash', label: t('orders.payment_types.cash') },
                            { value: 'postpaid', label: t('orders.payment_types.postpaid') },
                        ],
                    },
                    {
                        key: 'sale_type',
                        label: field('sale_type'),
                        options: [
                            { value: 'wholesale', label: t('orders.sale_types.wholesale') },
                            { value: 'retail', label: t('orders.sale_types.retail') },
                        ],
                    },
                    { key: 'discounted', label: list('filters.discount'), options: [{ value: '1', label: list('filters.discounted') }] },
                    { key: 'unpaid', label: list('filters.payment'), options: [{ value: '1', label: list('filters.unpaid') }] },
                ]}
                sorts={[
                    largestFirst(t, 'orders', 'total_amount'),
                    ...(abilities?.see_cost ? [largestFirst(t, 'orders', 'profit'), largestFirst(t, 'orders', 'profit_margin_percentage')] : []),
                    largestFirst(t, 'orders', 'discount'),
                    largestFirst(t, 'orders', 'remaining'),
                    { column: 'date', direction: 'asc' as const, label: list('sorts.oldest') },
                ]}
                toolbar={(response) => (
                    <>
                        <div className="w-52">
                            <SearchSelect endpoint="/options/customers" value={customerId ? Number(customerId) : null} onChange={setCustomer} placeholder={field('customer_id')} />
                        </div>
                        <div className="w-44">
                            <SearchSelect endpoint="/options/cashiers" value={cashierId ? Number(cashierId) : null} onChange={setParam('cashier_id')} placeholder={list('filters.cashier')} />
                        </div>
                        <DateInput className="h-9 w-auto" value={from} onChange={(picked) => setParam('from')(picked)} aria-label={list('filters.from')} title={list('filters.from')} />
                        <DateInput className="h-9 w-auto" value={until} onChange={(picked) => setParam('until')(picked)} aria-label={list('filters.until')} title={list('filters.until')} />
                        {(response?.can as { create?: boolean } | undefined)?.create && (
                            <ButtonLink to="/orders/create" variant="primary" size="sm" icon={<Plus className="size-4" />}>
                                {t('admin.actions.new')}
                            </ButtonLink>
                        )}
                    </>
                )}
                rowHref={(order) => `/orders/${order.id}`}
                selectable={bulk.selectable}
                bulkActions={bulk.buttons}
                columns={[
                    { key: 'id', header: '#', sortable: true, className: 'w-16', cell: (order) => <span className="text-muted tabular-nums">{order.id}</span> },
                    {
                        key: 'customer',
                        header: field('customer_id'),
                        cell: (order) => (
                            <span className="inline-flex items-center gap-2 font-medium">
                                {order.customer?.name ?? '—'}
                                {order.deleted_at && <Badge tone="danger">{t('admin.actions.deleted')}</Badge>}
                            </span>
                        ),
                    },
                    { key: 'date', header: field('date'), sortable: true, cell: (order) => <span className="tabular-nums">{date(order.date)}</span> },
                    { key: 'payment_type', header: field('payment_type'), cell: (order) => <EnumBadgeView value={order.payment_type} /> },
                    { key: 'items_count', header: field('items_count'), align: 'end', cell: (order) => number(order.items_count) },
                    { key: 'total_amount', header: field('total_amount'), sortable: true, align: 'end', cell: (order) => <span className="font-medium tabular-nums">{money(order.total_amount)}</span> },
                    { key: 'down_payment', header: field('down_payment'), sortable: true, align: 'end', cell: (order) => (order.down_payment ? number(order.down_payment) : '-') },
                    { key: 'weekly_payment', header: field('weekly_payment'), sortable: true, align: 'end', cell: (order) => (order.weekly_payment ? number(order.weekly_payment) : '-') },
                    {
                        key: 'remaining',
                        header: field('remaining'),
                        sortable: true,
                        align: 'end',
                        cell: (order) => <span className={order.remaining > 0 ? 'text-danger tabular-nums' : 'tabular-nums'}>{number(order.remaining)}</span>,
                    },
                    { key: 'total_cost', header: field('total_cost'), sortable: true, align: 'end', cell: (order) => number(order.total_cost), hidden: !abilities?.see_cost },
                    {
                        key: 'discount',
                        header: field('discount'),
                        sortable: true,
                        align: 'end',
                        onlyWhen: (state) => state.sort === 'discount' || Boolean(state.filters.discounted),
                        cell: (order) =>
                            order.amount - order.total_amount > 0.0001 ? (
                                <span className="inline-flex items-baseline gap-1.5">
                                    <span dir="ltr" className="tabular-nums">
                                        -{number(order.amount - order.total_amount)}
                                    </span>
                                    <Share value={order.discount_percentage} />
                                </span>
                            ) : (
                                <span className="text-faint">—</span>
                            ),
                    },
                    {
                        key: 'profit',
                        header: field('profit'),
                        sortable: true,
                        align: 'end',
                        cell: (order) => (
                            <span className="inline-flex items-baseline gap-1.5">
                                <span className="text-success tabular-nums">{number(order.profit)}</span>
                                <Share value={order.profit_margin_percentage} />
                            </span>
                        ),
                        hidden: !abilities?.see_cost,
                    },
                    { key: 'cashier', header: field('cashier_id'), cell: (order) => order.cashier ?? '—' },
                ]}
                rowActions={(order) => [
                    { label: t('admin.actions.view'), icon: <Eye className="size-4" />, onSelect: () => navigate(`/orders/${order.id}`) },
                    { label: t('admin.actions.edit'), icon: <Pencil className="size-4" />, onSelect: () => navigate(`/orders/${order.id}/edit`), hidden: !order.can.update },
                    ...actions.items(order).filter((item) => item.label !== t('admin.actions.edit')),
                ]}
            />
            {actions.dialogs}
            {bulk.dialog}
        </>
    );
}

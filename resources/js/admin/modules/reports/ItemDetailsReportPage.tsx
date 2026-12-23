import { useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { Banknote, ChartPie, Hash, Layers, PackageSearch, Percent, ShoppingBag, Tag, TrendingUp } from 'lucide-react';
import { cn, money, number, percentOf } from '../../lib/format';
import { useT } from '../../lib/i18n';
import { Badge, Card, CardHeader, Empty, Field, Tabs } from '../../components/ui';
import { PageHeader } from '../../components/PageHeader';
import { SearchSelect } from '../../components/SearchSelect';
import { QueryError } from '../../pages/NotFound';
import { ItemThumb } from '../catalog/ItemsPage';
import { SalesByTypePanels, StockModal, stockLine, type SalesByType, type StockBreakdown } from '../catalog/ItemSales';
import { columnLabel, PeriodBar, ReportTable, useReport, useReportParams, type ReportPayload } from './shared';
import { ProfitCell, Share } from '../../components/ItemName';

interface LineRow {
    order: number;
    date: string;
    customer: string | null;
    sale_type: string;
    sale_type_value: 'wholesale' | 'retail';
    quantity: string;
    pieces: number;
    dozens: number;
    unit_price: number;
    amount: number;
    /** The line's share of its order's discount. */
    discount: number;
    /** The discount ÷ what the line came to before it. */
    discount_percentage: number;
    /** What the line came to after its discount. */
    net: number;
    profit?: number;
    /** The profit ÷ what the line came to after its discount, for who may see the cost. */
    profit_margin_percentage?: number;
}

interface ReportItem {
    id: number;
    name: string;
    image_url: string | null;
    supplier: string | null;
    category: string | null;
    pieces_per_packet: number | null;
    sale_price: number;
    retail_piece_price: number;
    available_quantity: number;
    stock: StockBreakdown;
    cost_price?: number;
    piece_cost_price?: number;
    purchase_prices?: { last: number; average: number; highest: number; lowest: number };
}

interface ItemDetailsPayload extends ReportPayload<LineRow, { item_id: number | null }> {
    summary: SalesByType | null;
    item: ReportItem | null;
}

/** One overview card: its label, its value, and how wholesale and retail share it. */
function Kpi({ icon, label, value, split, tone }: { icon: ReactNode; label: string; value: ReactNode; split?: ReactNode; tone?: 'success' }) {
    return (
        <div className="card flex min-h-[112px] flex-col justify-between gap-3 p-5">
            <div className="flex items-center gap-2.5">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-lg bg-subtle text-muted ring-1 ring-line [&_svg]:size-3.75">{icon}</span>
                <p className="truncate text-[13px] font-medium text-muted">{label}</p>
            </div>
            <div>
                <p className={cn('text-[26px] leading-none font-semibold tracking-[-0.02em] tabular-nums', tone === 'success' ? 'text-success' : 'text-ink')}>{value}</p>
                {split && <p className="mt-2 text-xs text-muted tabular-nums">{split}</p>}
            </div>
        </div>
    );
}

/** A label and its value, on one line of the prices card. */
function PriceLine({ label, value, tone }: { label: string; value: string; tone?: 'success' | 'muted' }) {
    return (
        <div className="flex items-baseline justify-between gap-3 py-2 text-sm">
            <span className="text-muted">{label}</span>
            <span className={cn('font-medium tabular-nums', tone === 'success' && 'text-success', tone === 'muted' && 'text-muted')}>{value}</span>
        </div>
    );
}

/**
 * Everything about one item in a period: who bought it wholesale and retail, for how much, what it earned, its prices, and its sale lines.
 * The item comes in the address, so the item's page opens the report already on it.
 */
export function ItemDetailsReportPage() {
    const t = useT();
    const { params, update } = useReportParams();
    const itemId = params.get('item_id');
    const [saleType, setSaleType] = useState<'all' | 'wholesale' | 'retail'>('all');
    const [showStock, setShowStock] = useState(false);
    const query = { from: params.get('from'), to: params.get('to'), item_id: itemId };
    const { data, error, isFetching } = useReport<ItemDetailsPayload>('item-details', query);

    if (error) return <QueryError error={error} />;

    const item = data?.item ?? null;
    const summary = data?.summary ?? null;
    const label = (key: string, values?: Record<string, string | number>) => t(`admin/reports.item_details.${key}`, values);
    const both = (wholesale: string, retail: string) => (
        <>
            {t('orders.sale_types.wholesale')} {wholesale}
            <span className="mx-1.5 text-faint">·</span>
            {t('orders.sale_types.retail')} {retail}
        </>
    );
    const hasProfit = summary?.wholesale.profit !== undefined;
    const discount = summary ? summary.wholesale.discount + summary.retail.discount : 0;
    const before = summary ? summary.wholesale.amount + summary.retail.amount : 0;
    const net = summary ? summary.wholesale.net + summary.retail.net : 0;
    const profit = summary ? (summary.wholesale.profit ?? 0) + (summary.retail.profit ?? 0) : 0;
    const rows = (data?.rows ?? []).filter((row) => saleType === 'all' || row.sale_type_value === saleType);
    const counts = { wholesale: data?.rows.filter((row) => row.sale_type_value === 'wholesale').length ?? 0, retail: data?.rows.filter((row) => row.sale_type_value === 'retail').length ?? 0 };

    return (
        <>
            <PageHeader title={data?.title ?? t('filament/reports/item_details.title')} description={label('description')} />
            <PeriodBar from={data?.from} to={data?.to} fetching={isFetching} excelUrl={item ? data?.excel_url : undefined} onFetch={(period) => update(period)}>
                <Field label={label('item')} className="w-full sm:w-72">
                    {(id) => (
                        <SearchSelect
                            id={id}
                            endpoint="/options/all-items"
                            value={itemId ? Number(itemId) : null}
                            initialLabel={item?.name}
                            initialImageUrl={item ? item.image_url : undefined}
                            placeholder={label('choose_item')}
                            onChange={(value) => update({ item_id: value === null ? null : String(value) })}
                        />
                    )}
                </Field>
            </PeriodBar>

            {data && !item ? (
                <div className="card">
                    <Empty icon={<PackageSearch className="size-5" />} title={label('choose_item')} description={label('choose_item_hint')} />
                </div>
            ) : (
                <div className={cn('flex flex-col gap-4', isFetching && 'opacity-60 transition-opacity')}>
                    {item && (
                        <>
                            <div className="card flex flex-wrap items-center gap-4 p-4">
                                <ItemThumb url={item.image_url} className="size-14 rounded-xl" />
                                <div className="min-w-0 flex-1">
                                    <Link to={`/items/${item.id}`} className="text-base font-semibold hover:text-accent">
                                        {item.name}
                                    </Link>
                                    <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted">
                                        {item.supplier && <Badge>{label('supplier', { name: item.supplier })}</Badge>}
                                        {item.category && <Badge>{label('category', { name: item.category })}</Badge>}
                                        {item.pieces_per_packet && <Badge>{label('packet', { pieces: item.pieces_per_packet })}</Badge>}
                                    </div>
                                </div>
                                <button type="button" onClick={() => setShowStock(true)} className="rounded-xl border border-line px-4 py-2.5 text-start transition-colors hover:border-accent/40 hover:bg-accent-soft">
                                    <span className="flex items-center gap-1.5 text-xs text-muted">
                                        <Layers className="size-3.5" />
                                        {t('admin/catalog.sales.stock_title')}
                                    </span>
                                    <span className="mt-0.5 block font-semibold text-success tabular-nums">{stockLine(t, item.stock, item.pieces_per_packet)}</span>
                                </button>
                            </div>
                            <StockModal open={showStock} onClose={() => setShowStock(false)} itemId={item.id} stock={item.stock} packetSize={item.pieces_per_packet} withReport={false} />
                        </>
                    )}

                    {summary && (
                        <div className={cn('grid grid-cols-1 gap-4 sm:grid-cols-2', hasProfit ? 'lg:grid-cols-3 xl:grid-cols-5' : 'lg:grid-cols-4')}>
                            <Kpi icon={<Banknote />} label={`${label('sales')} · ${label('net_hint')}`} value={money(net)} split={both(money(summary.wholesale.net), money(summary.retail.net))} />
                            <Kpi
                                icon={<Percent />}
                                label={label('discount')}
                                value={
                                    discount > 0 ? (
                                        <span className="inline-flex items-baseline gap-2">
                                            <span dir="ltr">-{money(discount)}</span>
                                            <Share value={percentOf(discount, before)} size="lg" />
                                        </span>
                                    ) : (
                                        money(0)
                                    )
                                }
                                split={discount > 0 ? label('before_discount', { amount: money(before) }) : label('no_discount')}
                            />
                            {hasProfit && (
                                <Kpi
                                    icon={<TrendingUp />}
                                    label={label('profit')}
                                    tone="success"
                                    value={
                                        <span className="inline-flex items-baseline gap-2">
                                            {money(profit)}
                                            <Share value={percentOf(profit, net)} size="lg" />
                                        </span>
                                    }
                                    split={both(money(summary.wholesale.profit), money(summary.retail.profit))}
                                />
                            )}
                            <Kpi
                                icon={<Hash />}
                                label={label('sold')}
                                value={t('admin/catalog.sales.dozens', { count: number(summary.wholesale.dozens + summary.retail.dozens) })}
                                split={both(
                                    summary.wholesale.packets !== null ? t('admin/catalog.sales.packets', { count: number(summary.wholesale.packets) }) : t('admin/catalog.sales.pieces', { count: number(summary.wholesale.pieces) }),
                                    t('admin/catalog.sales.pieces', { count: number(summary.retail.pieces) }),
                                )}
                            />
                            <Kpi icon={<ShoppingBag />} label={label('orders')} value={number(summary.wholesale.orders + summary.retail.orders)} split={both(number(summary.wholesale.orders), number(summary.retail.orders))} />
                        </div>
                    )}

                    {item && summary && (
                        <div className="grid grid-cols-1 gap-4 xl:grid-cols-3">
                            <Card className="xl:col-span-2">
                                <CardHeader icon={<ChartPie className="size-4.5" />} title={t('admin/catalog.sales.by_type_title')} />
                                <SalesByTypePanels
                                    withDiscount
                                    sales={summary}
                                    wholesaleHint={t('admin/catalog.sales.wholesale_hint', { price: money(item.sale_price) })}
                                    retailHint={t('admin/catalog.sales.retail_hint', { price: money(item.retail_piece_price) })}
                                />
                            </Card>
                            <Card>
                                <CardHeader icon={<Tag className="size-4.5" />} title={label('prices')} />
                                <div className="divide-y divide-line px-5 py-2">
                                    <PriceLine label={label('dozen_price')} value={money(item.sale_price)} />
                                    <PriceLine label={label('piece_price')} value={money(item.retail_piece_price)} />
                                    {item.cost_price !== undefined && (
                                        <>
                                            <PriceLine label={label('dozen_cost')} value={money(item.cost_price)} tone="muted" />
                                            <PriceLine label={label('piece_cost')} value={money(item.piece_cost_price)} tone="muted" />
                                            <PriceLine label={label('dozen_profit')} value={money(item.sale_price - item.cost_price)} tone="success" />
                                            <PriceLine label={label('piece_profit')} value={money(item.retail_piece_price - (item.piece_cost_price ?? 0))} tone="success" />
                                        </>
                                    )}
                                </div>
                                {item.purchase_prices && (
                                    <div className="border-t border-line px-5 py-3">
                                        <p className="mb-2 text-xs font-medium text-muted">{label('purchase_prices')}</p>
                                        <div className="grid grid-cols-4 gap-2 text-center">
                                            {(['last', 'average', 'highest', 'lowest'] as const).map((key) => (
                                                <div key={key} className="rounded-lg bg-subtle px-1 py-2">
                                                    <p className="text-[11px] text-muted">{label(key)}</p>
                                                    <p className="mt-0.5 text-sm font-semibold tabular-nums">{money(item.purchase_prices?.[key])}</p>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </Card>
                        </div>
                    )}

                    {(!data || item) && (
                        <div>
                            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                <p className="text-[13px] font-medium text-muted">{label('lines')}</p>
                                <Tabs
                                    value={saleType}
                                    onChange={(value) => setSaleType(value as typeof saleType)}
                                    tabs={[
                                        { value: 'all', label: `${label('all')} ${number(data?.rows.length ?? 0)}` },
                                        { value: 'wholesale', label: `${t('orders.sale_types.wholesale')} ${number(counts.wholesale)}` },
                                        { value: 'retail', label: `${t('orders.sale_types.retail')} ${number(counts.retail)}` },
                                    ]}
                                />
                            </div>
                            <ReportTable
                                rows={data ? rows : undefined}
                                rowKey={(row, index) => `${row.order}-${index}`}
                                columns={[
                                    {
                                        name: 'order',
                                        label: columnLabel(data, 'order', t('filament/reports/item_details.columns.order')),
                                        render: (row) => (
                                            <Link to={`/orders/${row.order}`} className="font-medium text-accent hover:underline">
                                                #{row.order}
                                            </Link>
                                        ),
                                    },
                                    { name: 'date', label: columnLabel(data, 'date', t('filament/reports/item_details.columns.date')), className: 'tabular-nums whitespace-nowrap' },
                                    { name: 'customer', label: columnLabel(data, 'customer', t('filament/reports/item_details.columns.customer')), render: (row) => row.customer ?? '—' },
                                    {
                                        name: 'sale_type',
                                        label: columnLabel(data, 'sale_type', t('filament/reports/item_details.columns.sale_type')),
                                        render: (row) => (
                                            <Badge tone={row.sale_type_value === 'retail' ? 'warning' : 'info'} dot>
                                                {row.sale_type}
                                            </Badge>
                                        ),
                                    },
                                    { name: 'quantity', label: columnLabel(data, 'quantity', t('filament/reports/item_details.columns.quantity')), numeric: true },
                                    {
                                        name: 'unit_price',
                                        label: columnLabel(data, 'unit_price', t('filament/reports/item_details.columns.unit_price')),
                                        numeric: true,
                                        render: (row) => (row.sale_type_value === 'retail' ? label('per_piece', { price: money(row.unit_price) }) : label('per_dozen', { price: money(row.unit_price) })),
                                    },
                                    { name: 'amount', label: columnLabel(data, 'amount', t('filament/reports/item_details.columns.amount')), numeric: true, render: (row) => money(row.amount) },
                                    {
                                        name: 'discount',
                                        label: columnLabel(data, 'discount', t('filament/reports/item_details.columns.discount')),
                                        numeric: true,
                                        className: 'text-muted',
                                        render: (row) =>
                                            row.discount > 0 ? (
                                                <span className="inline-flex items-baseline gap-1.5">
                                                    <span dir="ltr">-{money(row.discount)}</span>
                                                    <Share value={row.discount_percentage} />
                                                </span>
                                            ) : (
                                                '—'
                                            ),
                                    },
                                    { name: 'net', label: columnLabel(data, 'net', t('filament/reports/item_details.columns.net')), numeric: true, className: 'font-semibold', render: (row) => money(row.net) },
                                    ...(data?.columns.some((column) => column.name === 'profit')
                                        ? [{ name: 'profit', label: columnLabel(data, 'profit', t('filament/reports/item_details.columns.profit')), numeric: true, render: (row: LineRow) => <ProfitCell profit={row.profit} margin={row.profit_margin_percentage} asMoney /> }]
                                        : []),
                                ]}
                            />
                        </div>
                    )}
                </div>
            )}
        </>
    );
}

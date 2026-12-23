import type { ReactNode } from 'react';
import { FileChartColumn } from 'lucide-react';
import { cn, money, number, percentOf } from '../../lib/format';
import { useT } from '../../lib/i18n';
import { Badge, ButtonLink, Modal } from '../../components/ui';
import { Share } from '../../components/ItemName';

/**
 * What sold of an item wholesale (whole packets) and retail (pieces), as the API counts it: the amount before the orders' discounts,
 * the discount, and what it came to after it (net); the profit, after the discount, only for who may see the cost.
 */
export interface SalesByType {
    wholesale: { packets: number | null; pieces: number; dozens: number; amount: number; discount: number; net: number; orders: number; profit?: number };
    retail: { pieces: number; dozens: number; amount: number; discount: number; net: number; orders: number; profit?: number };
}

/** What is on the shelf: the whole packets, and each opened packet with the pieces still in it. */
export interface StockBreakdown {
    pieces: number;
    whole_packets: number;
    loose_pieces: number;
    open_packets: { power: string | null; colors: string[]; pieces_left: number }[];
}

/** The address of the item details report, opened on one item. */
export const itemReportUrl = (itemId: number) => `/reports/item-details?item_id=${itemId}`;

/** A thin bar, filled by its share. */
function Bar({ share, className }: { share: number; className: string }) {
    return (
        <span className="block h-1.5 w-full overflow-hidden rounded-full bg-subtle">
            <span className={cn('block h-full rounded-full', className)} style={{ width: `${Math.max(0, Math.min(1, share)) * 100}%` }} />
        </span>
    );
}

/** The quantity in stock in one short line: the whole packets, and the loose pieces of the opened ones when there are any. */
export function stockLine(t: ReturnType<typeof useT>, stock: StockBreakdown, packetSize: number | null): string {
    if (!packetSize) return t('admin/catalog.sales.pieces', { count: number(stock.pieces) });
    return stock.loose_pieces > 0
        ? t('admin/catalog.sales.stock_line', { packets: number(stock.whole_packets), pieces: number(stock.loose_pieces) })
        : t('admin/catalog.sales.stock_whole', { packets: number(stock.whole_packets) });
}

/** The window behind the available quantity: the whole packets, each opened packet and what is left in it, and what can sell wholesale and retail. */
export function StockModal({ open, onClose, itemId, stock, packetSize, withReport = true }: { open: boolean; onClose: () => void; itemId: number; stock: StockBreakdown; packetSize: number | null; withReport?: boolean }) {
    const t = useT();
    const tile = (label: string, value: string, tone: 'info' | 'warning') => (
        <div className="rounded-xl border border-line p-3.5">
            <Badge tone={tone} dot>
                {label}
            </Badge>
            <p className="mt-2 text-lg font-semibold tabular-nums">{value}</p>
        </div>
    );

    return (
        <Modal
            open={open}
            onClose={onClose}
            title={t('admin/catalog.sales.stock_title')}
            footer={
                withReport && (
                    <ButtonLink to={itemReportUrl(itemId)} variant="primary" icon={<FileChartColumn className="size-4" />}>
                        {t('admin/catalog.sales.full_report')}
                    </ButtonLink>
                )
            }
        >
            <div className="flex flex-col gap-5">
                <div>
                    <p className="text-2xl font-semibold tabular-nums">{stockLine(t, stock, packetSize)}</p>
                    <p className="mt-1 text-sm text-muted tabular-nums">{t('admin/catalog.sales.equals_pieces', { pieces: number(stock.pieces) })}</p>
                </div>

                {packetSize ? (
                    <div className="divide-y divide-line rounded-xl border border-line">
                        <div className="flex items-center justify-between gap-3 px-4 py-3">
                            <div>
                                <p className="text-sm font-medium">{t('admin/catalog.sales.whole_packets')}</p>
                                <p className="text-xs text-muted">{t('admin/catalog.sales.packet_of', { pieces: number(packetSize) })}</p>
                            </div>
                            <p className="font-semibold tabular-nums">{t('admin/catalog.sales.packets', { count: number(stock.whole_packets) })}</p>
                        </div>
                        {stock.open_packets.map((packet, index) => (
                            <div key={index} className="flex flex-col gap-2 px-4 py-3">
                                <div className="flex items-center justify-between gap-3">
                                    <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                        <p className="text-sm font-medium">{t('admin/catalog.sales.open_packet')}</p>
                                        {packet.power !== null && <Badge tone="info">{packet.power}</Badge>}
                                        {packet.colors.length > 0 && <span className="truncate text-xs text-muted">{packet.colors.join('، ')}</span>}
                                    </div>
                                    <p className="shrink-0 text-sm font-semibold text-[var(--color-warning-ink)] tabular-nums">
                                        {t('admin/catalog.sales.left_of', { left: number(packet.pieces_left), size: number(packetSize) })}
                                    </p>
                                </div>
                                <Bar share={packet.pieces_left / packetSize} className="bg-warning" />
                            </div>
                        ))}
                    </div>
                ) : null}

                {packetSize ? (
                    <div className="grid grid-cols-2 gap-3">
                        {tile(t('admin/catalog.sales.sellable_wholesale'), t('admin/catalog.sales.packets', { count: number(stock.whole_packets) }), 'info')}
                        {tile(t('admin/catalog.sales.sellable_retail'), t('admin/catalog.sales.pieces', { count: number(stock.pieces) }), 'warning')}
                    </div>
                ) : null}
                {packetSize ? <p className="text-xs leading-5 text-muted">{t('admin/catalog.sales.sellable_hint')}</p> : null}
            </div>
        </Modal>
    );
}

/** One line of a sale type's side: its label and its value. */
function Line({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-3 py-1.5 text-sm">
            <span className="text-muted">{label}</span>
            <span className="font-medium tabular-nums">{children}</span>
        </div>
    );
}

/**
 * Wholesale beside retail: what each sold, for how much after the orders' discounts, in how many orders, and what it earned, with each
 * one's share of the amount. With the discount (the item details report), each one also says its discount and what it was before it.
 */
export function SalesByTypePanels({ sales, wholesaleHint, retailHint, withDiscount = false }: { sales: SalesByType; wholesaleHint?: string; retailHint?: string; withDiscount?: boolean }) {
    const t = useT();
    const total = sales.wholesale.net + sales.retail.net;
    const share = (amount: number) => (total > 0 ? amount / total : 0);
    const percent = (amount: number) => `${Math.round(share(amount) * 100)}%`;
    const profit = (sale: SalesByType['wholesale'] | SalesByType['retail']) =>
        sale.profit !== undefined && (
            <Line label={t('admin/catalog.sales.profit')}>
                <span className="inline-flex items-baseline gap-1.5">
                    <span className="text-success">{money(sale.profit)}</span>
                    <Share value={percentOf(sale.profit, sale.net)} />
                </span>
            </Line>
        );
    const amount = (sale: SalesByType['wholesale'] | SalesByType['retail']) => (
        <>
            <p className="text-2xl font-semibold tabular-nums">{money(sale.net)}</p>
            {withDiscount && sale.discount > 0 && <p className="mt-0.5 text-xs text-muted tabular-nums">{t('admin/reports.item_details.before_discount', { amount: money(sale.amount) })}</p>}
        </>
    );
    const discount = (sale: SalesByType['wholesale'] | SalesByType['retail']) =>
        withDiscount && (
            <Line label={t('admin/reports.item_details.discount')}>
                {sale.discount > 0 ? (
                    <span className="inline-flex items-baseline gap-1.5">
                        <span dir="ltr" className="text-muted">
                            -{money(sale.discount)}
                        </span>
                        <Share value={percentOf(sale.discount, sale.amount)} />
                    </span>
                ) : (
                    <span className="font-normal text-muted">{t('admin/reports.item_details.no_discount')}</span>
                )}
            </Line>
        );

    if (total <= 0 && sales.wholesale.pieces <= 0 && sales.retail.pieces <= 0) {
        return <p className="px-5 py-6 text-center text-sm text-muted">{t('admin/catalog.sales.no_sales')}</p>;
    }

    return (
        <div className="flex flex-col gap-4 p-5">
            <div>
                <div className="flex h-2 w-full overflow-hidden rounded-full bg-subtle">
                    <span className="h-full bg-info" style={{ width: `${share(sales.wholesale.net) * 100}%` }} />
                    <span className="h-full bg-warning" style={{ width: `${share(sales.retail.net) * 100}%` }} />
                </div>
                <div className="mt-1.5 flex justify-between text-xs text-muted tabular-nums">
                    <span>
                        {t('orders.sale_types.wholesale')} {percent(sales.wholesale.net)}
                    </span>
                    <span>
                        {t('orders.sale_types.retail')} {percent(sales.retail.net)}
                    </span>
                </div>
            </div>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div className="rounded-xl border border-line p-4">
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <Badge tone="info" dot>
                            {t('orders.sale_types.wholesale')}
                        </Badge>
                        {wholesaleHint && <span className="text-xs text-muted">{wholesaleHint}</span>}
                    </div>
                    {amount(sales.wholesale)}
                    <div className="mt-2 divide-y divide-line">
                        <Line label={t('admin/reports.item_details.sold')}>
                            {sales.wholesale.packets !== null ? t('admin/catalog.sales.packets', { count: number(sales.wholesale.packets) }) : t('admin/catalog.sales.pieces', { count: number(sales.wholesale.pieces) })}
                            <span className="ms-1.5 text-xs font-normal text-muted">{t('admin/catalog.sales.equals_dozens', { dozens: number(sales.wholesale.dozens) })}</span>
                        </Line>
                        <Line label={t('admin/catalog.sales.orders')}>{number(sales.wholesale.orders)}</Line>
                        {discount(sales.wholesale)}
                        {profit(sales.wholesale)}
                    </div>
                </div>
                <div className="rounded-xl border border-line p-4">
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <Badge tone="warning" dot>
                            {t('orders.sale_types.retail')}
                        </Badge>
                        {retailHint && <span className="text-xs text-muted">{retailHint}</span>}
                    </div>
                    {amount(sales.retail)}
                    <div className="mt-2 divide-y divide-line">
                        <Line label={t('admin/reports.item_details.sold')}>
                            {t('admin/catalog.sales.pieces', { count: number(sales.retail.pieces) })}
                            <span className="ms-1.5 text-xs font-normal text-muted">{t('admin/catalog.sales.equals_dozens', { dozens: number(sales.retail.dozens) })}</span>
                        </Line>
                        <Line label={t('admin/catalog.sales.orders')}>{number(sales.retail.orders)}</Line>
                        {discount(sales.retail)}
                        {profit(sales.retail)}
                    </div>
                </div>
            </div>
        </div>
    );
}

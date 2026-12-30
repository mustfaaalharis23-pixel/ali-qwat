import { useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { Image as ImageIcon, Minus, Package, Plus, Search, ShoppingCart, Trash2, TriangleAlert, Truck, X } from 'lucide-react';
import { api, ApiError } from '../../lib/api';
import { cn, money, number } from '../../lib/format';
import { useCreateAnother, useForm, useSave } from '../../lib/form';
import { useT } from '../../lib/i18n';
import { CreateAnotherButton } from '../../components/CreateAnotherButton';
import { Badge, Button, Card, CardBody, CardHeader, DateInput, Empty, Field, Input, MoneyInput, PageSpinner, Select, Skeleton, Textarea, toast, toneOf } from '../../components/ui';
import { PageHeader } from '../../components/PageHeader';
import { SearchSelect } from '../../components/SearchSelect';
import { QueryError } from '../../pages/NotFound';
import type { CartLineInput, CartSummary, ItemCard, SaleType } from './types';
import { ItemPicture } from '../../components/ItemName';

interface EditData {
    id: number;
    customer_id: number;
    customer_name: string | null;
    payment_type: string;
    date: string;
    notes: string | null;
    weekly_payment: number | null;
    discount: number;
    discount_dinars: number | null;
    dinar_rate: number | null;
    has_payments: boolean;
    sale_type: SaleType;
    lines: CartLineInput[];
}

const today = () => {
    const now = new Date();
    const pad = (value: number) => String(value).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
};

type LineIdentity = Pick<CartLineInput, 'item_id' | 'lens_power_id' | 'colors' | 'sold_color_id'>;

const sameLine = (a: LineIdentity, b: LineIdentity) =>
    a.item_id === b.item_id &&
    (a.lens_power_id ?? null) === (b.lens_power_id ?? null) &&
    (a.sold_color_id ?? null) === (b.sold_color_id ?? null) &&
    JSON.stringify([...a.colors].sort((x, y) => x.color_id - y.color_id)) === JSON.stringify([...b.colors].sort((x, y) => x.color_id - y.color_id));

/** The new sale page and the edit of an order: the same checkout cart. */
export function OrderFormPage() {
    const { id } = useParams();
    const { data, isLoading, error } = useQuery({ queryKey: ['record', 'orders', id, 'edit'], queryFn: () => api.get<{ data: EditData }>(`/orders/${id}/edit`), enabled: Boolean(id) });
    if (id && isLoading) return <PageSpinner />;
    if (id && (error || !data)) return <QueryError error={error} />;
    return <CheckoutForm key={id ?? 'new'} order={data?.data ?? null} />;
}

/**
 * The checkout cart (the panel's CreateOrder and EditOrder, built like the app's checkout): the seller searches the items, chooses a
 * power and the colors of the packets on an item's card, and adds whole packets; the cart beside them shows each line with its pieces,
 * its dozens at the price of a dozen, and the total, with one discount off the whole sale (an amount or a percent). The prices and
 * every sale rule are the server's. On an edit, an order with payments keeps its customer and its payment type, and its down payment
 * is not edited. A new retail line takes its item's piece price. A saved line keeps its original price.
 */
function CheckoutForm({ order }: { order: EditData | null }) {
    const t = useT();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const another = useCreateAnother();
    const key = 'filament/resources/order.';
    const field = (name: string) => t(`${key}fields.${name}`);
    const checkout = (name: string, replace?: Record<string, string | number>) => t(`${key}checkout.${name}`, replace);

    const form = useForm({
        customer_id: (order?.customer_id ?? null) as number | null,
        payment_type: order?.payment_type ?? '',
        date: order?.date ?? today(),
        notes: order?.notes ?? '',
        down_payment: '',
        weekly_payment: order?.weekly_payment ? String(order.weekly_payment) : '',
        dinar_rate: order?.dinar_rate == null ? null : String(order.dinar_rate),
    });
    const [saleType, setSaleType] = useState<SaleType>(order?.sale_type ?? 'wholesale');
    const retail = saleType === 'retail';
    /** What a cart line counts: its pieces on a retail sale, its whole packets on a wholesale one. */
    const countKey = retail ? 'pieces' : 'packets';
    const [cart, setCart] = useState<CartLineInput[]>(order?.lines ?? []);
    const [discountPercent, setDiscountPercent] = useState<number | null>(null);
    const dinarRate = form.values.dinar_rate;
    const [lastPreviewRate, setLastPreviewRate] = useState<string | null>(null);
    // The discount is typed in dinars, as the seller and the customer speak; the server keeps it in dinars and in dollars at the sale's rate.
    const [discountDinars, setDiscountDinars] = useState<string>(order?.discount_dinars ? String(order.discount_dinars) : '');
    const [searchText, setSearchText] = useState('');
    const [search, setSearch] = useState('');
    /** The category the item cards are shown of; null shows every category. */
    const [categoryId, setCategoryId] = useState<number | null>(null);
    const [chosenPowers, setChosenPowers] = useState<Record<string, number | 'none'>>({});
    const [chosenTypes, setChosenTypes] = useState<Record<string, string>>({});
    const [chosenRetailColors, setChosenRetailColors] = useState<Record<string, string>>({});
    const [typed, setTyped] = useState<Record<number, string>>({});

    useEffect(() => {
        const timer = setTimeout(() => setSearch(searchText.trim()), 300);
        return () => clearTimeout(timer);
    }, [searchText]);

    const typedRate = dinarRate || null;
    const discountInDinars = discountPercent === null ? Number(discountDinars || 0) : null;
    const body = { order_id: order?.id, sale_type: saleType, search, item_category_id: categoryId, cart, chosen_powers: chosenPowers, chosen_types: chosenTypes, discount_dinars: discountInDinars, discount_percent: discountPercent, dinar_rate: typedRate };
    const { data, isLoading, isFetching, fetchStatus, isPlaceholderData, error: previewError, refetch } = useQuery({
        queryKey: ['sales-checkout', body],
        queryFn: () => api.post<{ items: ItemCard[]; summary: CartSummary }>('/orders/checkout', body),
        placeholderData: keepPreviousData,
    });
    const rateError = (previewError instanceof ApiError ? previewError.errors.dinar_rate?.[0] : undefined) ?? form.errors.dinar_rate;
    const previousPreview = rateError ? queryClient.getQueryData<typeof data>(['sales-checkout', { ...body, dinar_rate: lastPreviewRate }]) : undefined;
    const cartLines = data?.summary.lines ?? previousPreview?.summary.lines ?? [];
    const items = (data?.items ?? previousPreview?.items ?? []).map((card) => {
        const colorKey = card.lineKey ?? '';
        const colorOptions = retail ? card.retailColors : [];
        const selectedColor = colorOptions.length === 1
            ? colorOptions[0]
            : colorOptions.find((color) => String(color.id) === chosenRetailColors[colorKey]);
        const cardLine = card.line;
        const inCart = cardLine ? cart.find((entry) => sameLine(entry, { ...cardLine, sold_color_id: selectedColor?.id }))?.[countKey] ?? 0 : 0;
        const coloredRetail = retail && Boolean(cardLine?.colors.length);
        const cannotAdd = card.isOutOfStock || (coloredRetail && (!selectedColor || selectedColor.piecesLeft === 0));

        return { card, colorKey, colorOptions, selectedColor, inCart, cannotAdd };
    });
    const summary = fetchStatus === 'idle' && !isPlaceholderData && !previewError && !rateError ? data?.summary : undefined;
    // What is left after the down payment, paid off at the weekly payment: how many weeks, around which date, and the last payment
    // when it is smaller. Only on a new sale, since an edited order may already have payments on it.
    const weeklyPlan = (() => {
        const weekly = Number(form.values.weekly_payment) || 0;
        const left = Math.round(((summary?.total ?? 0) - (Number(form.values.down_payment) || 0)) * 100) / 100;
        if (order || weekly <= 0 || left <= 0) return null;
        const weeks = Math.ceil(left / weekly - 0.000001);
        const last = Math.round((left - weekly * (weeks - 1)) * 100) / 100;
        const end = new Date(`${form.values.date}T00:00:00`);
        end.setDate(end.getDate() + weeks * 7);
        const endText = `${end.getFullYear()}-${String(end.getMonth() + 1).padStart(2, '0')}-${String(end.getDate()).padStart(2, '0')}`;
        return (
            <span className="font-medium text-info">
                {checkout('weeks_to_finish', { weeks, date: endText })}
                {last < weekly - 0.001 && checkout('last_payment', { amount: money(last) })}
            </span>
        );
    })();
    const discountTooBig = discountPercent !== null ? discountPercent >= 100 : Boolean(summary && summary.subtotalDinars > 0 && (discountInDinars ?? 0) >= summary.subtotalDinars);
    const isPostpaid = form.values.payment_type === 'postpaid';
    const iqd = t('metrics.currencies.IQD');

    const { setValues } = form;
    useEffect(() => {
        if (!data || isPlaceholderData) return;
        setLastPreviewRate(typedRate);
        if (dinarRate === null) {
            setValues((current) => current.dinar_rate === null ? { ...current, dinar_rate: String(data.summary.dinarRate) } : current);
        }
    }, [data, isPlaceholderData, typedRate, dinarRate, setValues]);
    const locked = Boolean(order?.has_payments);

    const notEnough = (left: { packets: number; pieces: number; dozens: string }) =>
        toast.error(retail ? checkout('not_enough_pieces', { pieces: left.pieces }) : checkout('not_enough', { packets: left.packets, dozens: left.dozens }));

    const addToCart = (card: ItemCard, soldColor?: ItemCard['retailColors'][number]) => {
        if (!card.line) return notEnough({ packets: 0, pieces: 0, dozens: '0' });
        if (retail && card.line.colors.length > 0 && !soldColor) return;
        const line = { ...card.line, sold_color_id: soldColor?.id };
        const wanted = Math.max(1, Math.floor(Number(typed[card.id] || 1)));
        const left = retail ? Math.min(card.piecesLeft, soldColor?.piecesLeft ?? card.piecesLeft) : card.packetsLeft;
        let count = (cart.find((entry) => sameLine(entry, line))?.[countKey] ?? 0) + wanted;
        if (count > left) {
            notEnough({ packets: card.packetsLeft, pieces: left, dozens: card.dozensLeft });
            count = left;
        }
        if (count <= 0) return;
        setCart((current) => {
            const exists = current.some((entry) => sameLine(entry, line));
            return exists ? current.map((entry) => (sameLine(entry, line) ? { ...entry, [countKey]: count } : entry)) : [...current, { ...line, [countKey]: count }];
        });
        setTyped((current) => ({ ...current, [card.id]: '' }));
    };

    const lineMatch = (index: number) => {
        const line = cartLines[index];
        return line ? (entry: CartLineInput) => sameLine(entry, { item_id: line.item_id, lens_power_id: line.lens_power_id, colors: line.colorIds, sold_color_id: line.soldColorId }) : null;
    };

    const setCount = (index: number, count: number) => {
        const line = cartLines[index];
        const match = lineMatch(index);
        if (!line || !match) return;
        if (count <= 0) {
            setCart((current) => current.filter((entry) => !match(entry)));
            return;
        }
        const left = retail ? line.piecesLeft : line.packetsLeft;
        if (count > left) {
            notEnough({ packets: line.packetsLeft, pieces: line.piecesLeft, dozens: line.dozensLeft });
            count = left;
        }
        setCart((current) => current.map((entry) => (match(entry) ? { ...entry, [countKey]: count } : entry)));
    };

    const changeSaleType = (type: SaleType) => {
        if (order || type === saleType) return;
        if (cart.length > 0) toast.info(checkout('sale_type_clears_cart'));
        setCart([]);
        setTyped({});
        setSaleType(type);
    };

    const setDiscountMode = (mode: 'amount' | 'percent') => {
        if (!summary) return;
        if (mode === 'percent' && discountPercent === null) setDiscountPercent(summary.subtotalDinars > 0 ? Math.round((summary.discountDinars / summary.subtotalDinars) * 10000) / 100 : 0);
        if (mode === 'amount') {
            setDiscountDinars(summary.discountDinars > 0 ? String(summary.discountDinars) : '');
            setDiscountPercent(null);
        }
    };

    const save = useSave(
        (quoteToken: string) => {
            const payload = {
                ...form.values,
                down_payment: !order && isPostpaid && form.values.down_payment !== '' ? Number(form.values.down_payment) : null,
                weekly_payment: isPostpaid && form.values.weekly_payment !== '' ? Number(form.values.weekly_payment) : null,
                discount_dinars: discountInDinars,
                discount_percent: discountPercent,
                dinar_rate: typedRate ?? (dinarRate === null ? summary?.dinarRate : null),
                sale_type: saleType,
                lines: cart,
                quote_token: quoteToken,
            };
            return order ? api.put<{ data: { id: number } }>(`/orders/${order.id}`, payload) : api.post<{ data: { id: number } }>('/orders', payload);
        },
        {
            invalidate: ['list', 'record', 'sales', 'metric'],
            success: order ? t('admin.actions.saved') : t('admin/sales.orders.created'),
            onSuccess: (result) => another.after(() => navigate(`/orders/${result.data.id}`)),
            onError: (error) => {
                form.fail(error);
                if (error instanceof ApiError && error.status === 422 && error.errors.quote_token) {
                    void queryClient.invalidateQueries({ queryKey: ['sales-checkout'] });
                }
            },
        },
    );

    const submit = () => {
        if (cart.length === 0) return toast.error(checkout('cart_empty'));
        if (save.isPending || !summary?.quoteToken) return;
        save.mutate(summary.quoteToken);
    };

    const checkoutErrors = { ...form.errors };
    if (previewError instanceof ApiError && previewError.status === 422) {
        for (const [field, messages] of Object.entries(previewError.errors)) {
            checkoutErrors[field] = messages[0];
        }
    }
    const cartErrors = Object.entries(checkoutErrors).filter(([field]) =>
        field.startsWith('lines.') || ['items', 'lines', 'sold_color_id', 'quantity', 'discount', 'order', 'quote_token'].includes(field),
    );

    return (
        <>
            <PageHeader
                breadcrumbs={[{ label: t(`${key}plural_label`), to: '/orders' }, ...(order ? [{ label: `#${order.id}`, to: `/orders/${order.id}` }] : [])]}
                title={order ? `${t('admin.actions.edit')} #${order.id}` : `${t('admin.actions.new')} · ${t(`${key}label`)}`}
                actions={<Button onClick={() => navigate(order ? `/orders/${order.id}` : '/orders')}>{t('admin.actions.cancel')}</Button>}
            />

            <Card className="mb-5">
                <CardBody className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <Field label={field('sale_type')} required error={checkoutErrors.sale_type} hint={order ? checkout('sale_type_locked') : checkout('sale_type_hint')}>
                        {() => (
                            <div className="inline-flex w-full rounded-lg bg-subtle p-0.5 text-sm">
                                {(['wholesale', 'retail'] as const).map((type) => (
                                    <button
                                        key={type}
                                        type="button"
                                        disabled={Boolean(order) && type !== saleType}
                                        onClick={() => changeSaleType(type)}
                                        className={cn(
                                            'flex-1 rounded-md px-3 py-1.5 transition-colors disabled:cursor-not-allowed disabled:opacity-50',
                                            type === saleType ? (type === 'retail' ? 'bg-warning-soft font-semibold text-warning-ink shadow-sm' : 'bg-surface font-semibold shadow-sm') : 'text-muted hover:text-ink',
                                        )}
                                    >
                                        {t(`orders.sale_types.${type}`)}
                                    </button>
                                ))}
                            </div>
                        )}
                    </Field>
                    <Field label={field('customer_id')} required error={form.errors.customer_id} hint={locked ? t('orders.validation.paid_order_keeps_customer') : undefined}>
                        {(fieldId) => (
                            <SearchSelect
                                id={fieldId}
                                endpoint="/options/customers"
                                value={form.values.customer_id}
                                initialLabel={order?.customer_name}
                                disabled={locked}
                                invalid={Boolean(form.errors.customer_id)}
                                onChange={(value) => form.set('customer_id', value === null ? null : Number(value))}
                            />
                        )}
                    </Field>
                    <Field label={field('payment_type')} required error={form.errors.payment_type} hint={locked ? t('orders.validation.paid_order_keeps_payment_type') : undefined}>
                        {(fieldId) => (
                            <Select
                                id={fieldId}
                                value={form.values.payment_type}
                                disabled={locked}
                                invalid={Boolean(form.errors.payment_type)}
                                placeholder={t('admin.form.choose')}
                                options={[
                                    { value: 'cash', label: t('orders.payment_types.cash') },
                                    { value: 'postpaid', label: t('orders.payment_types.postpaid') },
                                ]}
                                onChange={(event) => form.set('payment_type', event.target.value)}
                            />
                        )}
                    </Field>
                    <Field label={field('date')} required error={form.errors.date}>
                        {(fieldId) => <DateInput id={fieldId} value={form.values.date} invalid={Boolean(form.errors.date)} onChange={(picked) => form.set('date', picked)} />}
                    </Field>
                </CardBody>
            </Card>

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_380px]">
                <Card>
                    <CardHeader
                        icon={<Package className="size-4.5" />}
                        title={field('items')}
                        actions={
                            <div className="flex w-full flex-wrap items-center justify-end gap-2 sm:w-auto">
                                <div className="w-44 max-w-full">
                                    <SearchSelect
                                        endpoint="/options/item-categories"
                                        value={categoryId}
                                        onChange={(value) => setCategoryId(value === null ? null : Number(value))}
                                        placeholder={checkout('all_categories')}
                                    />
                                </div>
                                <div className="relative w-64 max-w-full">
                                    <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-faint" />
                                    <Input value={searchText} onChange={(event) => setSearchText(event.target.value)} placeholder={checkout('search')} className="h-9 ps-9" />
                                </div>
                            </div>
                        }
                    />
                    <CardBody className="relative">
                        {isFetching && !isLoading && <div className="absolute inset-x-0 top-0 h-0.5 animate-pulse bg-accent/60" />}
                        {isLoading && (
                            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {Array.from({ length: 6 }).map((_, index) => (
                                    <Skeleton key={index} className="h-44" />
                                ))}
                            </div>
                        )}
                        {!isLoading && !rateError && items.length === 0 && <Empty title={checkout('no_results')} />}
                        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            {items.map(({ card, colorKey, colorOptions, selectedColor, inCart, cannotAdd }) => (
                                <div key={card.id} className={cn('flex flex-col gap-3 rounded-xl border border-line p-3.5', inCart > 0 && 'border-accent/50 bg-accent-soft/20', card.isOutOfStock && 'border-warning/50 bg-warning-soft/30')}>
                                    <div className="flex items-start gap-3">
                                        <div className="flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-subtle text-faint">
                                            {card.image ? <img src={card.image} alt="" className="size-full object-cover" /> : <ImageIcon className="size-5" />}
                                        </div>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate font-medium">{card.name}</p>
                                            <p className="text-xs text-muted">
                                                <span className="font-semibold text-accent tabular-nums">
                                                    {rateError ? '—' : retail ? card.piecePriceDinars : card.priceDinars} {iqd}
                                                </span>{' '}
                                                / {retail ? checkout('per_piece') : checkout('per_dozen')} · <span dir="ltr" className="tabular-nums">{retail ? card.piecePrice : card.price} $</span>
                                                {retail && card.isDividedPiecePrice && <span className="ms-1.5 text-[11px] text-faint">({checkout('divided_price')})</span>}
                                            </p>
                                            <p className="text-xs text-muted">{checkout('packet_size', { pieces: card.piecesPerPacket })}</p>
                                        </div>
                                    </div>

                                    {card.powers.length > 0 && (
                                        <div>
                                            <p className="mb-1 text-[11px] font-medium text-muted">{checkout('power')}</p>
                                            <div className="flex flex-wrap gap-1">
                                                {card.powers.map((power) => (
                                                    <button
                                                        key={power.id ?? 'none'}
                                                        type="button"
                                                        onClick={() => setChosenPowers((current) => ({ ...current, [card.id]: power.id ?? 'none' }))}
                                                        className={cn('rounded-md border px-2 py-1 text-xs tabular-nums', power.isSelected ? 'border-accent bg-accent text-white' : 'border-line hover:bg-subtle')}
                                                        title={checkout('dozens', { value: power.dozens })}
                                                    >
                                                        {power.value}
                                                    </button>
                                                ))}
                                            </div>
                                        </div>
                                    )}

                                    {card.showsTypes && (
                                        <div>
                                            <p className="mb-1 text-[11px] font-medium text-muted">{checkout('packet_colors')}</p>
                                            <div className="flex flex-col gap-1">
                                                {card.types.map((type) => (
                                                    <button
                                                        key={type.key}
                                                        type="button"
                                                        onClick={() => setChosenTypes((current) => ({ ...current, [`${card.id}|${card.powerKey}`]: type.key }))}
                                                        className={cn('flex items-center justify-between gap-2 rounded-md border px-2 py-1 text-start text-xs', type.isSelected ? 'border-accent bg-accent-soft/60' : 'border-line hover:bg-subtle')}
                                                    >
                                                        <span className="truncate">{type.colors.length ? type.colors.map((color) => `${color.name} ${color.pieces}`).join(' · ') : checkout('no_colors')}</span>
                                                        <span className="shrink-0 text-muted tabular-nums">
                                                            {retail && type.loosePieces > 0 ? checkout('packets_and_loose', { packets: type.packets, pieces: type.loosePieces }) : checkout('packets', { value: type.packets })}
                                                        </span>
                                                    </button>
                                                ))}
                                            </div>
                                        </div>
                                    )}

                                    <div className="mt-auto space-y-2">
                                        {card.isOutOfStock ? (
                                            <div className="space-y-1 rounded-lg border border-warning/40 bg-warning-soft/60 px-2.5 py-2 text-xs">
                                                <p className="flex items-center gap-1.5 font-semibold text-warning">
                                                    <TriangleAlert className="size-3.5 shrink-0" />
                                                    {checkout('zero_quantity')}
                                                </p>
                                                <p className={cn('flex items-center gap-1.5', card.incomingDozens ? 'font-medium text-info' : 'text-muted')}>
                                                    <Truck className="size-3.5 shrink-0" />
                                                    {card.incomingDozens ? checkout('incoming', { dozens: card.incomingDozens }) : checkout('nothing_incoming')}
                                                </p>
                                                {card.incoming.length > 0 && (
                                                    <ul className="space-y-1 pt-0.5">
                                                        {card.incoming.map((entry) => (
                                                            <li key={entry.stage.value} className="flex items-center justify-between gap-2">
                                                                <Badge tone={toneOf(entry.stage.color)} dot>
                                                                    {entry.stage.label}
                                                                </Badge>
                                                                <span className="font-semibold tabular-nums text-ink">{checkout('dozens', { value: entry.dozens })}</span>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                )}
                                            </div>
                                        ) : (
                                            <p className="text-xs text-muted">
                                                {retail
                                                    ? checkout('available_pieces', { packets: card.packetsLeft, loose: card.loosePieces, pieces: card.piecesLeft })
                                                    : checkout('available', { dozens: card.dozensLeft, packets: card.packetsLeft })}
                                            </p>
                                        )}
                                        {inCart > 0 && (
                                            <p className="text-xs font-medium text-accent">
                                                {retail ? checkout('in_cart_pieces', { pieces: inCart }) : `${t('admin/sales.checkout.in_cart', { packets: inCart })} · ${card.inCartBreakdown ?? ''}`}
                                            </p>
                                        )}
                                        {colorOptions.length > 1 && (
                                            <Select
                                                aria-label={checkout('sold_color')}
                                                value={selectedColor ? String(selectedColor.id) : ''}
                                                placeholder={checkout('choose_sold_color')}
                                                options={colorOptions.map((color) => ({
                                                    value: String(color.id),
                                                    label: checkout('color_stock', { color: color.name, pieces: number(color.piecesLeft) }),
                                                }))}
                                                onChange={(event) => setChosenRetailColors((current) => ({ ...current, [colorKey]: event.target.value }))}
                                            />
                                        )}
                                        <div className="flex gap-2">
                                            <Input
                                                type="number"
                                                min={1}
                                                dir="ltr"
                                                placeholder="1"
                                                disabled={cannotAdd}
                                                value={typed[card.id] ?? ''}
                                                onChange={(event) => setTyped((current) => ({ ...current, [card.id]: event.target.value }))}
                                                onKeyDown={(event) => event.key === 'Enter' && addToCart(card, selectedColor)}
                                                className="h-8 w-20 text-center"
                                                aria-label={retail ? checkout('pieces_label') : checkout('packets_label')}
                                            />
                                            <Button size="sm" variant="primary" className="flex-1" icon={<Plus className="size-3.5" />} disabled={cannotAdd} onClick={() => addToCart(card, selectedColor)}>
                                                {checkout('add')}
                                            </Button>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </CardBody>
                </Card>

                <Card className="lg:sticky lg:top-20">
                    <CardHeader
                        icon={<ShoppingCart className="size-4.5" />}
                        title={checkout('cart')}
                        actions={
                            cart.length > 0 && (
                                <Button size="sm" variant="ghost" icon={<X className="size-3.5" />} onClick={() => { setCart([]); setDiscountDinars(''); setDiscountPercent(null); }}>
                                    {checkout('clear')}
                                </Button>
                            )
                        }
                    />
                    {cart.length === 0 ? (
                        <Empty icon={<ShoppingCart className="size-5" />} title={checkout('cart_empty')} description={retail ? checkout('cart_empty_hint_retail') : checkout('cart_empty_hint')} />
                    ) : (
                        <ul className="divide-y divide-line">
                            {cartLines.map((line, index) => {
                                const match = lineMatch(index);
                                const entry = match ? cart.find(match) : undefined;
                                const count = entry?.[countKey] ?? (retail ? line.pieces : line.packets);
                                return (
                                <li key={line.key} className="px-5 py-3">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="flex min-w-0 items-start gap-2.5">
                                            <ItemPicture url={line.image} className="size-10" />
                                            <div className="min-w-0">
                                            <p className="truncate text-sm font-medium">{line.name}</p>
                                            <div className="mt-1 flex flex-wrap gap-1">
                                                {line.power !== null && <Badge tone="info">{checkout('power_value', { value: String(line.power) })}</Badge>}
                                                {line.colors.map((color) => (
                                                    <Badge key={color.name}>{`${color.name} ${color.pieces}`}</Badge>
                                                ))}
                                            </div>
                                        </div>
                                        </div>
                                        <button type="button" onClick={() => setCount(index, 0)} className="rounded-md p-1 text-faint hover:bg-danger-soft hover:text-danger" aria-label={checkout('remove')}>
                                            <Trash2 className="size-4" />
                                        </button>
                                    </div>
                                    <div className="mt-2 flex items-center justify-between gap-3">
                                        <div className="flex items-center rounded-lg border border-line">
                                            <button type="button" className="p-1.5 text-muted hover:text-ink" onClick={() => setCount(index, count - 1)} aria-label={checkout('remove')}>
                                                <Minus className="size-3.5" />
                                            </button>
                                            <input
                                                type="number"
                                                dir="ltr"
                                                value={count}
                                                onChange={(event) => setCount(index, Math.floor(Number(event.target.value) || 0))}
                                                className="w-12 bg-transparent text-center text-sm tabular-nums outline-none"
                                                aria-label={retail ? checkout('pieces_label') : checkout('packets_label')}
                                            />
                                            <button type="button" className="p-1.5 text-muted hover:text-ink" onClick={() => setCount(index, count + 1)} aria-label={checkout('add')}>
                                                <Plus className="size-3.5" />
                                            </button>
                                        </div>
                                        <span className="text-sm font-semibold tabular-nums">
                                            <span className="text-accent">
                                                {summary ? line.totalDinarsText : '—'} {iqd}
                                            </span>
                                        </span>
                                    </div>
                                    {retail && (
                                        <p className="mt-2 text-xs text-muted">
                                            {field('piece_price')} <bdi className="tabular-nums">{number(line.piecePrice)} $</bdi>
                                        </p>
                                    )}
                                    {summary && <p className="mt-1 text-xs text-muted tabular-nums">{line.breakdown}</p>}
                                </li>
                                );
                            })}
                        </ul>
                    )}

                    <div className="space-y-4 border-t border-line px-5 py-4">
                        {cartLines.length > 0 && (
                            <div className="grid grid-cols-2 gap-2">
                                {[
                                    retail
                                        ? { label: checkout('pieces_label'), value: cartLines.reduce((sum, line) => sum + line.pieces, 0) }
                                        : { label: checkout('packets_label'), value: cartLines.reduce((sum, line) => sum + line.packets, 0) },
                                    { label: checkout('dozens_label'), value: cartLines.reduce((sum, line) => sum + line.pieces, 0) / 12 },
                                ].map((count) => (
                                    <div key={count.label} className="rounded-xl border border-line bg-subtle/60 px-3 py-2">
                                        <p className="text-xs text-muted">{count.label}</p>
                                        <p className="mt-0.5 text-lg font-semibold tabular-nums">{summary ? number(count.value) : '—'}</p>
                                    </div>
                                ))}
                            </div>
                        )}
                        <div className="flex items-center justify-between gap-3 rounded-xl bg-info-soft/60 px-3 py-2.5">
                            <div className="min-w-0">
                                <p className="text-[13px] font-medium">{field('dinar_rate')}</p>
                                {rateError ? <p id="dinar-rate-error" role="alert" className="text-xs text-danger">{rateError}</p> : summary && <p className="text-xs font-medium text-info tabular-nums">{checkout('per_dollar', { value: number(summary.dinarRate * 10) })}</p>}
                            </div>
                            <label className="flex shrink-0 items-center gap-1.5 text-xs text-muted">
                                <span dir="ltr">100 $ =</span>
                                <MoneyInput
                                    dir="ltr"
                                    value={dinarRate}
                                    onChange={(value) => form.set('dinar_rate', value)}
                                    invalid={Boolean(rateError)}
                                    aria-describedby={rateError ? 'dinar-rate-error' : undefined}
                                    aria-label={field('dinar_rate')}
                                    className="h-8 w-20 text-center font-semibold text-info"
                                />
                                <span>{checkout('dinar_rate_unit')}</span>
                            </label>
                        </div>

                        <div className="space-y-3 text-sm">
                            <div className="flex justify-between">
                                <span className="text-muted">{checkout('subtotal')}</span>
                                <span className="font-semibold tabular-nums">{summary?.subtotalDinarsText ?? '—'}</span>
                            </div>

                            <div className="space-y-2">
                                <div className="flex items-center justify-between">
                                    <span className="text-muted">{checkout('discount')}</span>
                                    <div className="inline-flex rounded-lg bg-subtle p-0.5 text-xs">
                                        {(['amount', 'percent'] as const).map((mode) => (
                                            <button
                                                key={mode}
                                                type="button"
                                                onClick={() => setDiscountMode(mode)}
                                                className={cn('rounded-md px-2.5 py-1', (mode === 'percent') === (discountPercent !== null) ? 'bg-surface font-medium shadow-sm' : 'text-muted')}
                                            >
                                                {mode === 'percent' ? '%' : iqd}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <MoneyInput
                                        dir="ltr"
                                        value={discountPercent ?? discountDinars}
                                        placeholder="0"
                                        aria-label={checkout('discount')}
                                        invalid={discountTooBig}
                                        onChange={(value) => {
                                            if (discountPercent !== null) setDiscountPercent(Math.min(100, Number(value) || 0));
                                            else setDiscountDinars(value);
                                        }}
                                        className="h-9 flex-1 text-center font-semibold"
                                    />
                                    <span className="w-12 shrink-0 text-center text-xs text-muted">{discountPercent !== null ? '%' : iqd}</span>
                                </div>
                                {discountPercent !== null && (
                                    <div className="flex gap-1.5">
                                        {[5, 10, 15, 20, 25].map((percent) => (
                                            <button
                                                key={percent}
                                                type="button"
                                                onClick={() => setDiscountPercent(percent)}
                                                className={cn(
                                                    'flex-1 rounded-lg border py-1 text-xs tabular-nums transition-colors',
                                                    discountPercent === percent ? 'border-warning/40 bg-warning-soft font-semibold text-warning-ink' : 'border-line text-muted hover:bg-hover',
                                                )}
                                            >
                                                {percent}%
                                            </button>
                                        ))}
                                    </div>
                                )}
                                {discountTooBig ? (
                                    <p className="text-xs text-danger">{checkout('discount_too_big')}</p>
                                ) : (
                                    summary &&
                                    summary.discountDinars > 0 && (
                                        <p className="flex justify-between text-xs">
                                            <span className="text-muted">{checkout('discount_value')}</span>
                                            <span className="font-semibold text-warning-ink tabular-nums">− {summary.discountDinarsText}</span>
                                        </p>
                                    )
                                )}
                                {!discountTooBig && summary && summary.losingItems.length > 0 && (
                                    <p className="flex items-start gap-1.5 rounded-lg border border-danger/30 bg-danger-soft/60 px-2.5 py-2 text-xs font-medium text-danger">
                                        <TriangleAlert className="mt-px size-3.5 shrink-0" />
                                        {checkout('discount_makes_items_lose', { items: summary.losingItems.join(' · ') })}
                                    </p>
                                )}
                            </div>

                            <div className="flex items-center justify-between rounded-xl bg-success-soft px-3 py-3">
                                <span className="text-base font-semibold text-success">{checkout('net_total')}</span>
                                <span className="text-end">
                                    <span className="block text-xl font-bold text-success tabular-nums">
                                        {summary?.totalDinarsText ?? '—'} {iqd}
                                    </span>
                                    {summary && (
                                        <span dir="ltr" className="block text-xs text-success/70 tabular-nums">
                                            {summary.totalText} $
                                        </span>
                                    )}
                                </span>
                            </div>
                        </div>
                        <p className="text-xs text-faint">{checkout('rounding_note')}</p>

                        {isPostpaid && !order && (
                            <Field label={<>{field('down_payment')} <span className="text-xs font-normal text-info">({checkout('in_dollars_note')})</span></>} error={form.errors.down_payment}>
                                {(fieldId) => <MoneyInput id={fieldId} dir="ltr" placeholder={checkout('optional')} value={form.values.down_payment} invalid={Boolean(form.errors.down_payment)} onChange={(value) => form.set('down_payment', value)} />}
                            </Field>
                        )}
                        {isPostpaid && (
                            <Field label={<>{field('weekly_payment')} <span className="text-xs font-normal text-info">({checkout('in_dollars_note')})</span></>} error={form.errors.weekly_payment} hint={weeklyPlan ?? checkout('weekly_payment_hint')}>
                                {(fieldId) => <MoneyInput id={fieldId} dir="ltr" placeholder={checkout('optional')} value={form.values.weekly_payment} invalid={Boolean(form.errors.weekly_payment)} onChange={(value) => form.set('weekly_payment', value)} />}
                            </Field>
                        )}
                        <Field label={field('notes')} error={form.errors.notes}>
                            {(fieldId) => <Textarea id={fieldId} rows={2} placeholder={checkout('optional')} value={form.values.notes} onChange={(event) => form.set('notes', event.target.value)} />}
                        </Field>

                        {cartErrors.length > 0 && (
                            <ul role="alert" className="space-y-1 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
                                {cartErrors.map(([field, message]) => <li key={field}>{message}</li>)}
                            </ul>
                        )}

                        {previewError && !(previewError instanceof ApiError && previewError.status === 422) && (
                            <Button className="w-full" loading={isFetching} onClick={() => void refetch()}>
                                {checkout('refresh_total')}
                            </Button>
                        )}
                        <Button
                            variant="primary"
                            className="w-full"
                            loading={save.isPending || isFetching}
                            disabled={!summary?.quoteToken}
                            onClick={() => {
                                another.ask(false);
                                submit();
                            }}
                        >
                            {order ? t('admin.actions.save_changes') : checkout('confirm')}
                        </Button>
                        {!order && <CreateAnotherButton another={another} className="w-full" disabled={save.isPending || !summary?.quoteToken} onClick={submit} />}
                    </div>
                </Card>
            </div>
        </>
    );
}


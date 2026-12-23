import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ArrowLeftRight, ListTree, Send } from 'lucide-react';
import { api } from '../../lib/api';
import { cn, money, number } from '../../lib/format';
import { useForm, useSave } from '../../lib/form';
import { useT } from '../../lib/i18n';
import { Button, ConfirmDialog, DescriptionList, Field, Modal, MoneyInput, Select, Skeleton, Textarea, toast } from '../../components/ui';
import { InfoButton, RemoteMetric } from '../../components/MetricCard';
import { SourcesModal } from '../../components/MetricSources';
import { PageHeader } from '../../components/PageHeader';
import { QueryError } from '../../pages/NotFound';

interface Cashiers {
    label: string;
    explanation: string;
    example: string;
    description: string | null;
    can_transfer: boolean;
    /** The rate of the last sale, which the rate field starts at. */
    rate: number;
    cashiers: {
        id: number;
        name: string;
        dinars: number;
        dinars_text: string;
        money: number;
        money_text: string;
        /** The dollars of the customer payments held on them, which move as they are. */
        dollars: number;
        payments: HeldMoney;
        down_payments: HeldMoney;
    }[];
}

interface HeldMoney {
    amount: number;
    count: number;
}

/**
 * The transfer of the money on a cashier, or on anyone holding the dollars of the customer payments they took: choose who,
 * type the rate the dinars were changed at (as the market writes it, 170 for 100 $ = 170,000), and see at once what reaches
 * the accountant in dollars and the exchange difference, before transferring. The held dollars move in the same transfer as
 * they are, so someone holding only dollars is transferred without a rate.
 */
function CashierTransferCard() {
    const t = useT();
    const key = (name: string, replace?: Record<string, string>) => t(`metrics.cashier_money_transfer.${name}`, replace);
    const [cashierId, setCashierId] = useState('');
    const [confirming, setConfirming] = useState(false);
    const [rate, setRate] = useState('');
    const { data } = useQuery({ queryKey: ['dashboard', 'cashiers'], queryFn: () => api.get<Cashiers>('/dashboard/cashiers') });
    const transfer = useSave((body: { cashier_id: number; dollars?: number }) => api.post<{ message: string }>('/dashboard/cashiers/transfer', body), {
        invalidate: ['dashboard', 'metric'],
        onSuccess: (result) => {
            setConfirming(false);
            setCashierId('');
            setRate('');
            toast.success(result.message);
        },
    });
    const cashier = data?.cashiers.find((item) => String(item.id) === cashierId);
    const typedRate = Number(rate.replace(/,/g, '')) || 0;
    const rateOk = typedRate >= 100 && typedRate <= 300;
    const received = cashier && rateOk ? Math.round((cashier.dinars / (typedRate * 10)) * 100) / 100 : null;
    const difference = cashier && received !== null ? Math.round((received - cashier.money) * 100) / 100 : null;
    const differenceTone = difference === null || difference === 0 ? 'text-muted' : difference > 0 ? 'text-success' : 'text-danger';
    const signed = (value: number) => `${value > 0 ? '+' : value < 0 ? '−' : ''}${money(Math.abs(value))}`;
    const hasDinars = Boolean(cashier && cashier.dinars > 0);
    const hasDollars = Boolean(cashier && cashier.dollars > 0);
    const total = cashier ? (hasDinars ? (received === null ? null : Math.round((received + cashier.dollars) * 100) / 100) : cashier.dollars) : null;
    const ready = hasDinars ? received !== null && received > 0 : hasDollars;
    const holderLabel = (item: Cashiers['cashiers'][number]) =>
        [item.name, item.dinars > 0 || item.dollars <= 0 ? item.dinars_text : null, item.dollars > 0 ? `${number(item.dollars)} $` : null].filter(Boolean).join(' — ');
    const heldLines = cashier ? ([['payments_line', cashier.payments], ['down_payments_line', cashier.down_payments]] as const).filter(([, held]) => held.count > 0) : [];

    return (
        <div className="card flex flex-col gap-3 p-4.5 md:col-span-1 xl:col-span-2">
            <div className="flex items-start justify-between gap-2">
                <p className="text-[13px] font-medium text-muted">{data?.label ?? <Skeleton className="h-4 w-36" />}</p>
                {data && <InfoButton title={data.label} explanation={data.explanation} example={data.example} />}
            </div>
            <Select
                value={cashierId}
                onChange={(event) => {
                    setCashierId(event.target.value);
                    if (rate === '' && data) setRate(String(data.rate));
                }}
                options={(data?.cashiers ?? []).map((item) => ({ value: item.id, label: holderLabel(item) }))}
                placeholder={key('holder')}
            />

            {cashier && !hasDinars && !hasDollars && <p className="text-sm text-muted">{key('nothing_on')}</p>}

            {cashier && hasDinars && (
                <>
                    <div className="flex items-center justify-between gap-3 rounded-xl bg-info-soft/60 px-3 py-2.5">
                        <div className="min-w-0">
                            <p className="text-[13px] font-medium">{key('exchanged_at')}</p>
                            <p className={cn('text-xs', rate === '' || rateOk ? 'text-muted' : 'text-danger')}>{rate === '' || rateOk ? key('rate_hint') : key('rate_out_of_market')}</p>
                        </div>
                        <label className="flex shrink-0 items-center gap-1.5 text-xs text-muted">
                            <span dir="ltr">100 $ =</span>
                            <MoneyInput dir="ltr" value={rate} onChange={setRate} invalid={rate !== '' && !rateOk} aria-label={key('exchanged_at')} className="h-8 w-20 text-center font-semibold text-info" />
                            <span>{key('rate_unit')}</span>
                        </label>
                    </div>

                    <div className="grid grid-cols-3 gap-2 text-center">
                        <div className="rounded-xl bg-subtle px-2 py-2.5">
                            <p className="text-[11px] text-muted">{key('amount')}</p>
                            <p className="mt-1 text-sm font-semibold tabular-nums">{cashier.dinars_text}</p>
                        </div>
                        <div className={cn('rounded-xl px-2 py-2.5', hasDollars ? 'bg-subtle' : 'bg-accent-soft')}>
                            <p className="text-[11px] text-muted">{key(hasDollars ? 'dinars_in_dollars' : 'to_accountant')}</p>
                            <p className={cn('mt-1 text-sm tabular-nums', hasDollars ? 'font-semibold' : 'font-bold text-accent')}>{received === null ? '—' : money(received)}</p>
                        </div>
                        <div className="rounded-xl bg-subtle px-2 py-2.5">
                            <p className="text-[11px] text-muted">{key('difference')}</p>
                            <p dir="ltr" className={cn('mt-1 text-sm font-semibold tabular-nums', differenceTone)}>{difference === null ? '—' : signed(difference)}</p>
                        </div>
                    </div>

                </>
            )}

            {cashier && hasDollars && (
                <div className="rounded-xl bg-subtle px-3 py-2.5">
                    <div className="flex items-center justify-between gap-3">
                        <p className="text-[13px] font-medium">{key('held_dollars')}</p>
                        <p className={cn('text-sm tabular-nums', hasDinars ? 'font-semibold' : 'font-bold text-accent')}>{money(cashier.dollars)}</p>
                    </div>
                    <div className="mt-1.5 flex flex-col gap-1">
                        {heldLines.map(([name, held]) => (
                            <div key={name} className="flex items-center justify-between gap-3 text-xs text-muted">
                                <span>{key(name, { count: number(held.count) })}</span>
                                <span className="tabular-nums">{money(held.amount)}</span>
                            </div>
                        ))}
                    </div>
                    <p className="mt-1.5 text-[11px] text-muted">{key('dollars_as_they_are')}</p>
                </div>
            )}

            {cashier && hasDinars && hasDollars && (
                <div className="flex items-center justify-between gap-3 rounded-xl bg-accent-soft px-3 py-2.5">
                    <p className="text-[13px] font-medium">{key('to_accountant')}</p>
                    <p className="text-sm font-bold text-accent tabular-nums">{total === null ? '—' : money(total)}</p>
                </div>
            )}

            {cashier && (hasDinars || hasDollars) && data?.can_transfer && (
                <Button variant="primary" icon={<ArrowLeftRight className="size-4" />} disabled={!ready} onClick={() => setConfirming(true)}>
                    {key('transfer')}
                </Button>
            )}

            <ConfirmDialog
                open={confirming}
                onClose={() => setConfirming(false)}
                onConfirm={() => cashier && ready && transfer.mutate(hasDinars && received !== null ? { cashier_id: cashier.id, dollars: received } : { cashier_id: cashier.id })}
                loading={transfer.isPending}
                tone="primary"
                title={key('confirm_heading')}
                description={key(hasDinars && hasDollars ? 'confirm_description_both' : hasDollars ? 'confirm_description_payments' : 'confirm_description')}
                confirmLabel={key('transfer')}
            >
                <DescriptionList
                    columns={1}
                    items={[
                        { label: key('holder'), value: cashier?.name },
                        ...(hasDinars
                            ? [
                                  { label: key('amount'), value: cashier?.dinars_text },
                                  { label: key('exchanged_at'), value: `100 $ = ${number(typedRate)} ${key('rate_unit')}` },
                                  { label: key(hasDollars ? 'dinars_in_dollars' : 'to_accountant'), value: received === null ? '—' : money(received) },
                                  { label: key('difference'), value: difference === null ? '—' : <span dir="ltr">{signed(difference)}</span> },
                              ]
                            : []),
                        ...(hasDollars ? [{ label: key('held_dollars'), value: cashier ? money(cashier.dollars) : '—' }] : []),
                        ...(hasDinars && hasDollars ? [{ label: key('to_accountant'), value: total === null ? '—' : money(total) }] : []),
                    ]}
                />
            </ConfirmDialog>
        </div>
    );
}

interface YuanBoxData {
    label: string;
    explanation: string;
    example: string;
    yuan: number;
    yuan_text: string;
    cost: number;
    cost_text: string;
    average_rate: number | null;
    average_rate_text: string | null;
    min_rate: number;
    max_rate: number;
    can_transfer: boolean;
}

/**
 * The yuan box: the yuan held in China for the suppliers, what they cost in dollars, and the average rate they were bought at.
 * A transfer to China is typed as the dollars that left the accountant's box and the yuan received, and the rate they make
 * shows before saving, in red when it does not make sense.
 */
function YuanBoxCard() {
    const t = useT();
    const key = (name: string, replace?: Record<string, string | number>) => t(`metrics.yuan_box.${name}`, replace);
    const [open, setOpen] = useState(false);
    const [showSources, setShowSources] = useState(false);
    const form = useForm({ dollars: '', yuan: '', notes: '' });
    const { data } = useQuery({ queryKey: ['dashboard', 'yuan-box'], queryFn: () => api.get<YuanBoxData>('/dashboard/yuan-box') });
    const transfer = useSave((body: { dollars: number; yuan: number; notes: string | null }) => api.post<{ message: string }>('/dashboard/yuan-box/transfer', body), {
        invalidate: ['dashboard', 'metric', 'list'],
        onSuccess: (result) => {
            setOpen(false);
            form.reset();
            toast.success(result.message);
        },
        onError: form.fail,
    });
    const dollars = Number(form.values.dollars.replace(/,/g, '')) || 0;
    const received = Number(form.values.yuan.replace(/,/g, '')) || 0;
    const rate = dollars > 0 && received > 0 ? received / dollars : null;
    const rateOk = rate !== null && data !== undefined && rate >= data.min_rate && rate <= data.max_rate;

    return (
        <div className="card flex flex-col gap-2 p-4.5 md:col-span-1 xl:col-span-2">
            <div className="flex items-start justify-between gap-2">
                <p className="text-[13px] font-medium text-muted">{data?.label ?? <Skeleton className="h-4 w-28" />}</p>
                {data && <InfoButton title={data.label} explanation={data.explanation} example={data.example} />}
            </div>
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <p dir="ltr" className={cn('text-[1.875rem] leading-tight font-semibold tabular-nums', data && data.yuan < 0 && 'text-danger')}>
                        {data ? data.yuan_text : <Skeleton className="h-9 w-32" />} <span className="text-[13px] font-medium text-muted">¥</span>
                    </p>
                    {data && (
                        <p className="mt-1 text-xs text-muted">
                            {data.yuan > 0 ? (
                                <>
                                    <span className="font-medium text-info">{key('cost', { amount: `${data.cost_text} $` })}</span>
                                    {data.average_rate_text && <span dir="ltr"> · {key('rate', { rate: data.average_rate_text })}</span>}
                                </>
                            ) : (
                                key('empty')
                            )}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {data && (
                        <button type="button" onClick={() => setShowSources(true)} className="flex items-center gap-1 rounded-md px-1.5 py-1 text-[12px] font-medium text-accent transition-colors hover:bg-accent-soft">
                            <ListTree className="size-3.5" />
                            {t('metrics.sources.open')}
                        </button>
                    )}
                    {data?.can_transfer && (
                        <Button variant="primary" icon={<Send className="size-4" />} onClick={() => setOpen(true)}>
                            {key('transfer')}
                        </Button>
                    )}
                </div>
            </div>

            <SourcesModal endpoint="/dashboard/yuan-box" open={showSources} onClose={() => setShowSources(false)} />

            <Modal
                open={open}
                onClose={() => setOpen(false)}
                title={key('transfer')}
                description={key('description')}
                footer={
                    <>
                        <Button onClick={() => setOpen(false)}>{t('admin.actions.cancel')}</Button>
                        <Button variant="primary" loading={transfer.isPending} disabled={!rateOk} onClick={() => transfer.mutate({ dollars, yuan: received, notes: form.values.notes || null })}>
                            {key('save')}
                        </Button>
                    </>
                }
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={`${key('dollars')} ($)`} error={form.errors.dollars} hint={key('dollars_hint')} required>
                        {(id) => <MoneyInput id={id} dir="ltr" autoFocus value={form.values.dollars} onChange={(value) => form.set('dollars', value)} invalid={Boolean(form.errors.dollars)} />}
                    </Field>
                    <Field label={`${key('yuan')} (¥)`} error={form.errors.yuan} hint={key('yuan_hint')} required>
                        {(id) => <MoneyInput id={id} dir="ltr" value={form.values.yuan} onChange={(value) => form.set('yuan', value)} invalid={Boolean(form.errors.yuan)} />}
                    </Field>
                    {rate !== null && data && (
                        <p className={cn('rounded-xl px-3 py-2.5 text-sm font-medium sm:col-span-2', rateOk ? 'bg-info-soft/60 text-info' : 'bg-danger-soft text-danger')}>
                            {rateOk
                                ? key('rate_preview', { rate: number(rate, 4) })
                                : key('rate_out_of_market', { rate: number(rate, 2), min: number(data.min_rate), max: number(data.max_rate) })}
                        </p>
                    )}
                    <Field label={key('notes')} error={form.errors.notes} className="sm:col-span-2">
                        {(id) => <Textarea id={id} rows={2} value={form.values.notes} onChange={(event) => form.set('notes', event.target.value)} />}
                    </Field>
                </div>
            </Modal>
        </div>
    );
}

export function FinancialDashboardPage() {
    const t = useT();
    const { data, error } = useQuery({ queryKey: ['dashboard', 'financial'], queryFn: () => api.get<{ title: string; cards: string[]; can_transfer_cashier_money: boolean }>('/dashboard/financial') });

    if (error) return <QueryError error={error} />;

    return (
        <>
            <PageHeader title={data?.title ?? t('filament/pages/financial_dashboard.title')} />
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                {data && <RemoteMetric endpoint="/dashboard/metrics/accountant_balance" className="md:col-span-1 xl:col-span-2" />}
                {data?.can_transfer_cashier_money && <CashierTransferCard />}
                {data && <YuanBoxCard />}
                {data?.cards
                    .filter((key) => key !== 'accountant_balance')
                    .map((key) => (
                        <RemoteMetric key={key} endpoint={`/dashboard/metrics/${key}`} />
                    ))}
                {!data && Array.from({ length: 8 }).map((_, index) => <Skeleton key={index} className="h-28 rounded-[var(--radius-card)]" />)}
            </div>
        </>
    );
}

import { useState, type ReactNode } from 'react';
import { ArrowRightCircle, BadgeCheck, Eye, Lock, Pencil, Printer, QrCode, TriangleAlert, Undo2 } from 'lucide-react';
import { useNavigate } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, ApiError } from '../../lib/api';
import { number } from '../../lib/format';
import { useSave } from '../../lib/form';
import { useT } from '../../lib/i18n';
import { ConfirmDialog, Field, MoneyInput, Spinner, toast, type MenuItem } from '../../components/ui';
import { SearchSelect } from '../../components/SearchSelect';
import { useRecordActions } from '../../components/RecordActions';
import { RateDifference, toNumber, UnitInput, yuan, type EnumValue, type PurchaseInvoiceRow } from './shared';

type Pending = { kind: 'advance' | 'fix' | 'confirm' | 'revert'; invoice: PurchaseInvoiceRow } | null;

/** The bank's rate a received invoice is fixed at, and whether the user may type another one. */
type BankRate = { rate: number | null; source: EnumValue; can_change: boolean };

/** Goods go on the way only in a container: an invoice in none is moved there by choosing its container first. */
const needsContainer = (invoice: PurchaseInvoiceRow) => invoice.can.next_stage?.value === 'on_the_way' && invoice.container === null;

/** Receiving the goods in Iraq fixes the invoice's rate, so that move asks for it. */
const fixesRate = (invoice: PurchaseInvoiceRow) => invoice.can.next_stage?.value === 'received';

/**
 * The next steps of a purchase invoice, as the panel offers them: move it to its next stage, confirm it for the side it waits for
 * (writing its amount again), take back its last confirmation (a super user only), print it and its carton label, open it, edit it,
 * and delete or restore it. Each shows only when the server says the user may take it.
 */
export function useInvoiceActions(options: { onDeleted?: () => void } = {}) {
    const t = useT();
    const navigate = useNavigate();
    const [pending, setPending] = useState<Pending>(null);
    const [amount, setAmount] = useState('');
    const [amountError, setAmountError] = useState<string | undefined>();
    const [containerId, setContainerId] = useState<number | null>(null);
    const [containerError, setContainerError] = useState<string | undefined>();
    /** The fixed rate the user typed; null keeps the bank's. */
    const [rate, setRate] = useState<string | null>(null);
    const [rateError, setRateError] = useState<string | undefined>();
    const records = useRecordActions<PurchaseInvoiceRow>('/purchase-invoices', { label: (invoice) => invoice.name, onDeleted: options.onDeleted });
    const invalidate = ['list', 'record', 'metric', '/purchase-invoices'];
    const close = () => {
        setPending(null);
        setAmount('');
        setAmountError(undefined);
        setContainerId(null);
        setContainerError(undefined);
        setRate(null);
        setRateError(undefined);
    };
    const done = (result: { message: string }) => {
        toast.success(result.message);
        close();
    };

    /** A rate error shows under the rate field, any other as a toast. */
    const onRateError = (error: unknown) => {
        const message = error instanceof ApiError ? error.first('exchange_rate') : undefined;
        if (message) setRateError(message);
        else toast.error(error instanceof ApiError ? (error.first() ?? error.message) : String(error));
    };
    const advance = useSave(
        (body: { invoice: PurchaseInvoiceRow; rate: string | null }) =>
            api.post<{ message: string }>(`/purchase-invoices/${body.invoice.id}/advance-stage`, body.rate === null ? {} : { exchange_rate: body.rate }),
        { invalidate, onSuccess: done, onError: onRateError },
    );
    const fix = useSave(
        (body: { invoice: PurchaseInvoiceRow; rate: string | null }) =>
            api.post<{ message: string }>(`/purchase-invoices/${body.invoice.id}/fix-exchange-rate`, body.rate === null ? {} : { exchange_rate: body.rate }),
        { invalidate, onSuccess: done, onError: onRateError },
    );
    /** Adds the invoice to the chosen container, then moves it on the way. */
    const addAndAdvance = useSave(
        async (body: { invoice: PurchaseInvoiceRow; containerId: number }) => {
            await api.post(`/containers/${body.containerId}/invoices`, { ids: [body.invoice.id] });
            return api.post<{ message: string }>(`/purchase-invoices/${body.invoice.id}/advance-stage`);
        },
        { invalidate: [...invalidate, 'options'], onSuccess: done },
    );
    const submitAddAndAdvance = (invoice: PurchaseInvoiceRow) => {
        if (containerId === null) return setContainerError(t('filament/resources/purchase_invoice.actions.advance_stage.choose_container'));
        addAndAdvance.mutate({ invoice, containerId });
    };
    const revert = useSave((invoice: PurchaseInvoiceRow) => api.post<{ message: string }>(`/purchase-invoices/${invoice.id}/revert-confirmation`), { invalidate, onSuccess: done });
    const confirm = useSave((body: { invoice: PurchaseInvoiceRow; amount: string }) => api.post<{ message: string }>(`/purchase-invoices/${body.invoice.id}/confirm`, { amount: body.amount }), {
        invalidate,
        onSuccess: done,
        onError: (error) => {
            const message = error instanceof ApiError ? error.first('amount') : undefined;
            if (message) setAmountError(message);
            else toast.error(error instanceof ApiError ? (error.first() ?? error.message) : String(error));
        },
    });

    /** The next steps, shown as buttons on the invoice's page. */
    const steps = (invoice: PurchaseInvoiceRow): { advance: MenuItem; fix: MenuItem; confirm: MenuItem } => ({
        advance: {
            label: t('filament/resources/purchase_invoice.actions.advance_stage.label', { stage: invoice.can.next_stage?.label ?? '' }),
            icon: <ArrowRightCircle className="size-4" />,
            onSelect: () => setPending({ kind: 'advance', invoice }),
            hidden: !invoice.can.advance_stage,
        },
        fix: {
            label: t('filament/resources/purchase_invoice.actions.fix_exchange_rate.label'),
            icon: <Lock className="size-4" />,
            onSelect: () => setPending({ kind: 'fix', invoice }),
            hidden: !invoice.can.fix_exchange_rate,
        },
        confirm: {
            label: t('filament/resources/purchase_invoice.actions.confirm.label', { side: invoice.awaited_confirmation?.label ?? '' }),
            icon: <BadgeCheck className="size-4" />,
            onSelect: () => setPending({ kind: 'confirm', invoice }),
            hidden: !invoice.can.confirm,
        },
    });

    /**
     * Printing, taking back a confirmation, and deleting or restoring: the "More" menu of the invoice's page.
     * On the page, an invoice with payoffs (its initial payment too) hides its delete, and one that ever had payoffs its delete forever.
     */
    const more = (invoice: PurchaseInvoiceRow & { has_payoffs?: boolean; has_any_payoffs?: boolean }): MenuItem[] => [
        { label: t('filament/resources/purchase_invoice.actions.print'), icon: <Printer className="size-4" />, href: invoice.print_url, hidden: Boolean(invoice.deleted_at) },
        { label: t('filament/resources/purchase_invoice.actions.print_label'), icon: <QrCode className="size-4" />, href: invoice.label_url, hidden: Boolean(invoice.deleted_at) },
        {
            label: t('filament/resources/purchase_invoice.actions.revert_confirmation.label'),
            icon: <Undo2 className="size-4" />,
            tone: 'danger',
            onSelect: () => setPending({ kind: 'revert', invoice }),
            hidden: !invoice.can.revert_confirmation,
        },
        ...records.items({
            ...invoice,
            can: { ...invoice.can, delete: invoice.can.delete && !invoice.has_payoffs, force_delete: invoice.can.force_delete && !invoice.has_any_payoffs },
        }),
    ];

    /** Every action of a row of the list. */
    const items = (invoice: PurchaseInvoiceRow): MenuItem[] => {
        const { advance, fix: fixRate, confirm } = steps(invoice);
        return [
            advance,
            fixRate,
            confirm,
            { label: t('admin.actions.view'), icon: <Eye className="size-4" />, onSelect: () => navigate(`/purchase-invoices/${invoice.id}`), hidden: !invoice.can.view },
            { label: t('admin.actions.edit'), icon: <Pencil className="size-4" />, onSelect: () => navigate(`/purchase-invoices/${invoice.id}/edit`), hidden: !invoice.can.update },
            ...more(invoice),
        ];
    };

    const invoice = pending?.invoice;
    const toContainer = invoice !== undefined && needsContainer(invoice);
    const nextStage = invoice?.can.next_stage?.label ?? '';
    const asksRate = invoice !== undefined && ((pending?.kind === 'advance' && fixesRate(invoice)) || pending?.kind === 'fix');
    const bank = useQuery({ queryKey: ['purchases', 'bank-rate'], queryFn: () => api.get<BankRate>('/purchase-invoices/bank-rate'), enabled: asksRate, staleTime: 0, gcTime: 0 });
    const bankRate = bank.data?.rate ?? null;
    const shownRate = rate ?? (bankRate === null ? '' : String(bankRate));
    const initialRate = invoice?.initial_exchange_rate ?? null;
    const saveRate = () => {
        if (!invoice) return;
        if (pending?.kind === 'fix') fix.mutate({ invoice, rate });
        else advance.mutate({ invoice, rate });
    };
    const rateField = (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                saveRate();
            }}
        >
            <Field
                label={t('filament/resources/purchase_invoice.actions.advance_stage.fixed_rate')}
                error={rateError}
                required
                hint={
                    bank.isLoading ? (
                        <span className="flex items-center gap-1.5">
                            <Spinner className="size-3.5" />
                            {t('filament/resources/purchase_invoice.actions.advance_stage.fetching_rate')}
                        </span>
                    ) : bank.isError || (bank.isSuccess && bankRate === null) ? (
                        <span className="flex items-start gap-1.5 text-warning">
                            <TriangleAlert className="mt-0.5 size-3.5 shrink-0" />
                            {t('filament/resources/purchase_invoice.notifications.exchange_rate_unavailable.body')}
                        </span>
                    ) : (
                        bank.data &&
                        t('filament/resources/purchase_invoice.actions.advance_stage.rate_hint', {
                            source: bank.data.source.label,
                            initial: initialRate === null ? '—' : `1 $ = ${number(initialRate, 5)} ¥`,
                        })
                    )
                }
            >
                {(id) => (
                    <UnitInput
                        id={id}
                        autoFocus
                        prefix="1 $ ="
                        suffix="¥"
                        value={shownRate}
                        disabled={bank.isLoading || (bank.isSuccess && !bank.data.can_change)}
                        invalid={Boolean(rateError)}
                        onChange={(value) => {
                            setRate(value);
                            setRateError(undefined);
                        }}
                    />
                )}
            </Field>
            {invoice && shownRate !== '' && (
                <div className="mt-2">
                    <RateDifference initial={initialRate} fixed={toNumber(shownRate)} amount={invoice.amount} />
                </div>
            )}
        </form>
    );
    const dialogs: ReactNode = (
        <>
            {records.dialogs}
            <ConfirmDialog
                open={pending?.kind === 'advance' && toContainer}
                onClose={close}
                tone="primary"
                onConfirm={() => invoice && submitAddAndAdvance(invoice)}
                loading={addAndAdvance.isPending}
                title={t('filament/resources/purchase_invoice.actions.advance_stage.label', { stage: nextStage })}
                description={
                    <span className="flex items-start gap-2 text-warning">
                        <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                        {t('filament/resources/purchase_invoice.actions.advance_stage.needs_container', { stage: nextStage })}
                    </span>
                }
                confirmLabel={t('filament/resources/purchase_invoice.actions.advance_stage.add_and_advance')}
            >
                <Field label={t('filament/resources/purchase_invoice.actions.advance_stage.container')} error={containerError} required>
                    {(id) => (
                        <SearchSelect
                            id={id}
                            endpoint="/options/containers"
                            value={containerId}
                            invalid={Boolean(containerError)}
                            onChange={(value) => {
                                setContainerId(value === null ? null : Number(value));
                                setContainerError(undefined);
                            }}
                        />
                    )}
                </Field>
            </ConfirmDialog>
            <ConfirmDialog
                open={pending?.kind === 'advance' && !toContainer && !asksRate}
                onClose={close}
                tone="primary"
                onConfirm={() => invoice && advance.mutate({ invoice, rate: null })}
                loading={advance.isPending}
                title={t('filament/resources/purchase_invoice.actions.advance_stage.label', { stage: invoice?.can.next_stage?.label ?? '' })}
                description={t('filament/resources/purchase_invoice.actions.advance_stage.description')}
            />
            <ConfirmDialog
                open={asksRate}
                onClose={close}
                tone="primary"
                onConfirm={saveRate}
                loading={advance.isPending || fix.isPending}
                title={
                    pending?.kind === 'fix'
                        ? t('filament/resources/purchase_invoice.actions.fix_exchange_rate.label')
                        : t('filament/resources/purchase_invoice.actions.advance_stage.label', { stage: nextStage })
                }
                description={
                    pending?.kind === 'fix'
                        ? t('filament/resources/purchase_invoice.actions.fix_exchange_rate.description')
                        : t('filament/resources/purchase_invoice.actions.advance_stage.fixes_rate')
                }
            >
                {rateField}
            </ConfirmDialog>
            <ConfirmDialog
                open={pending?.kind === 'revert'}
                onClose={close}
                onConfirm={() => invoice && revert.mutate(invoice)}
                loading={revert.isPending}
                title={t('filament/resources/purchase_invoice.actions.revert_confirmation.label')}
                description={t('filament/resources/purchase_invoice.actions.revert_confirmation.description')}
            />
            <ConfirmDialog
                open={pending?.kind === 'confirm'}
                onClose={close}
                tone="primary"
                onConfirm={() => invoice && confirm.mutate({ invoice, amount })}
                loading={confirm.isPending}
                title={t('filament/resources/purchase_invoice.actions.confirm.heading', { side: invoice?.awaited_confirmation?.label ?? '' })}
                description={t('filament/resources/purchase_invoice.actions.confirm.description', { amount: yuan(invoice?.amount) })}
                confirmLabel={t('filament/resources/purchase_invoice.actions.confirm.submit')}
            >
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (invoice) confirm.mutate({ invoice, amount });
                    }}
                >
                    <Field label={t('filament/resources/purchase_invoice.actions.confirm.amount')} error={amountError} required>
                        {(id) => (
                            <div className="relative">
                                <MoneyInput id={id} autoFocus value={amount} onChange={setAmount} invalid={Boolean(amountError)} className="pe-8" />
                                <span className="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-sm text-faint">¥</span>
                            </div>
                        )}
                    </Field>
                </form>
            </ConfirmDialog>
        </>
    );

    return { items, steps, more, dialogs };
}

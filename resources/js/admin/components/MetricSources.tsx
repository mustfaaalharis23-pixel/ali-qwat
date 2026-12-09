import { useState, type ReactNode } from 'react';
import { useNavigate } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { ArrowRight, ChevronRight, ExternalLink, FileBarChart } from 'lucide-react';
import { api, type Query } from '../lib/api';
import { cn, date } from '../lib/format';
import { useT } from '../lib/i18n';
import { Modal, Skeleton } from './ui';

interface SourceLine {
    id: number;
    name: string;
    amount: string;
    raw: number;
    count: number;
}

interface SourceGroup {
    id: number;
    name: string;
    amount: string;
    raw: number;
    count: number;
    /** A group that does not open is only shown; its side links to its details instead. */
    opens: boolean;
    lines: SourceLine[];
}

interface SourceSide {
    type: 'input' | 'output';
    label: string;
    total: string;
    raw: number;
    /** What the count of a line counts, such as invoices or transfers. */
    count_label: string;
    /** A page with more details of this side, such as the payoffs report. */
    link: { label: string; path: string } | null;
    groups: SourceGroup[];
}

interface Sources {
    label: string;
    currency: string | null;
    total: string;
    summary: string;
    note: string | null;
    sides: SourceSide[];
}

interface SourceRows {
    total: string;
    can_open: boolean;
    rows: { id: number; name: string; reference: string; date: string; amount: string; path: string }[];
}

/** Where the modal stands: the whole number, one group, or the invoices of one line. */
interface Step {
    side: SourceSide['type'];
    group: number;
    line?: number;
}

const tones = {
    input: { text: 'text-success', bar: 'bg-success/70', dot: 'bg-success' },
    output: { text: 'text-danger', bar: 'bg-danger/70', dot: 'bg-danger' },
    total: { text: 'text-accent', bar: 'bg-accent/70', dot: 'bg-accent' },
};

/** The part's share of the whole in percent, between 0 and 100. */
const shareOf = (part: number, whole: number) => (whole > 0 ? Math.min(100, Math.max(0, (part / whole) * 100)) : 0);

const percent = (share: number) => (share > 0 && share < 1 ? '<1%' : `${Math.round(share)}%`);

const forward = <ChevronRight className="size-3.5 shrink-0 text-faint transition-colors group-hover:text-ink rtl:rotate-180" />;

/** One part of the number: its name, its amount and share, and a bar of that share. With onClick it opens the part's details. */
function ShareRow({ name, amount, share, tone, badge, onClick }: { name: string; amount: string; share: number; tone: keyof typeof tones; badge?: ReactNode; onClick?: () => void }) {
    const content = (
        <>
            <span className="flex items-center justify-between gap-3 text-[13.5px]">
                <span className="flex min-w-0 items-center gap-1.5 font-medium">
                    <span className="truncate">{name}</span>
                    {badge}
                </span>
                <span className="flex shrink-0 items-center gap-2">
                    <span className={cn('num font-semibold', tones[tone].text)}>{amount}</span>
                    <span className="num w-9 text-end text-[11.5px] text-faint">{percent(share)}</span>
                    {onClick && forward}
                </span>
            </span>
            <span className="mt-1.5 block h-1.5 overflow-hidden rounded-full bg-subtle">
                <span className={cn('block h-full rounded-full transition-[width] duration-500', tones[tone].bar)} style={{ width: `${share}%` }} />
            </span>
        </>
    );
    return onClick ? (
        <button type="button" onClick={onClick} className="group block w-full rounded-lg px-3 py-2.5 text-start transition-colors hover:bg-hover">
            {content}
        </button>
    ) : (
        <div className="px-3 py-2.5">{content}</div>
    );
}

/** How many rows a part has, such as invoices or transfers, named on hover. */
function CountBadge({ count, label }: { count: number; label: string }) {
    return (
        <span title={label} className="num rounded bg-subtle px-1.5 text-[11px] text-muted">
            {count}
        </span>
    );
}

/** What came in, what went out, and what is left, as three bars on one scale. */
function Flow({ sources }: { sources: Sources }) {
    const t = useT();
    const input = sources.sides.find((side) => side.type === 'input');
    const output = sources.sides.find((side) => side.type === 'output');
    const left = (input?.raw ?? 0) - (output?.raw ?? 0);
    const scale = Math.max(input?.raw ?? 0, output?.raw ?? 0, Math.abs(left));
    const rows = [
        { key: 'input', label: input?.label, amount: input?.total, raw: input?.raw ?? 0, tone: 'input' as const },
        { key: 'output', label: output?.label, amount: output?.total, raw: output?.raw ?? 0, tone: 'output' as const },
        { key: 'total', label: t('metrics.sources.remaining'), amount: sources.total, raw: Math.abs(left), tone: left < 0 ? ('output' as const) : ('total' as const) },
    ];

    return (
        <div className="space-y-2.5 rounded-xl border border-line p-4">
            {rows.map((row) => (
                <div key={row.key} className={cn('grid grid-cols-[7.5rem_1fr_auto] items-center gap-3 text-[13px]', row.key === 'total' && 'border-t border-line pt-2.5 font-semibold')}>
                    <span className="flex items-center gap-2 truncate">
                        <span className={cn('size-2 shrink-0 rounded-full', tones[row.tone].dot)} />
                        {row.label}
                    </span>
                    <span className="h-2.5 overflow-hidden rounded-full bg-subtle">
                        <span className={cn('block h-full rounded-full transition-[width] duration-500', tones[row.tone].bar)} style={{ width: `${shareOf(row.raw, scale)}%` }} />
                    </span>
                    <span className={cn('num text-end whitespace-nowrap', tones[row.tone].text)}>
                        {row.amount} <span className="text-[11px] font-medium text-faint">{sources.currency}</span>
                    </span>
                </div>
            ))}
        </div>
    );
}

/** The rows behind one line, the newest first, each opening its invoice in a new tab when the user may open invoices. */
function RowList({ endpoint, query, step, tone }: { endpoint: string; query?: Query; step: Required<Step>; tone: keyof typeof tones }) {
    const t = useT();
    const { data, isLoading } = useQuery({
        queryKey: ['metric', endpoint, 'sources', 'rows', step.group, step.line, query],
        queryFn: () => api.get<SourceRows>(`${endpoint}/sources/rows`, { ...query, group: step.group, line: step.line }),
    });

    if (isLoading || !data) {
        return (
            <div className="space-y-2">
                {[1, 2, 3].map((index) => (
                    <Skeleton key={index} className="h-11" />
                ))}
            </div>
        );
    }

    if (data.rows.length === 0) return <p className="py-6 text-center text-[13px] text-muted">{t('metrics.sources.no_invoices')}</p>;

    return (
        <div className="divide-y divide-line overflow-hidden rounded-xl border border-line">
            {data.rows.map((row) => {
                const content = (
                    <>
                        <span className="num w-22 shrink-0 text-[12px] text-muted">{date(row.date)}</span>
                        <span className="min-w-0 flex-1 truncate">
                            {row.name} <span className="num text-[11.5px] text-faint">{row.reference}</span>
                        </span>
                        <span className={cn('num shrink-0 font-semibold', tones[tone].text)}>{row.amount}</span>
                        {data.can_open && <ExternalLink className="size-3.5 shrink-0 text-faint group-hover:text-accent" />}
                    </>
                );
                return data.can_open ? (
                    <a key={row.id} href={`/app${row.path}`} target="_blank" rel="noreferrer" title={t('metrics.sources.open_invoice')} className="group flex items-center gap-3 px-4 py-2.5 text-[13.5px] transition-colors hover:bg-hover">
                        {content}
                    </a>
                ) : (
                    <div key={row.id} className="flex items-center gap-3 px-4 py-2.5 text-[13.5px]">
                        {content}
                    </div>
                );
            })}
        </div>
    );
}

/**
 * Where a card's number comes from, told with the numbers of now: a sentence, then what came in, what went out and what is left.
 * Any part opens step by step: a description, the lines under it, then the invoices themselves; a side may instead link to a page
 * with its details, such as the payoffs report. It is read only when it opens.
 */
export function SourcesModal({ endpoint, query, open, onClose }: { endpoint: string; query?: Query; open: boolean; onClose: () => void }) {
    const t = useT();
    const navigate = useNavigate();
    const [step, setStep] = useState<Step | null>(null);
    const { data, isLoading } = useQuery({
        queryKey: ['metric', endpoint, 'sources', query],
        queryFn: () => api.get<Sources>(`${endpoint}/sources`, query),
        enabled: open,
    });
    const side = data?.sides.find((item) => item.type === step?.side);
    const group = side?.groups.find((item) => item.id === step?.group);
    const line = group?.lines.find((item) => item.id === step?.line);
    const close = () => {
        setStep(null);
        onClose();
    };
    /** A group of a single line has nothing more to show than its invoices, so it opens them at once. */
    const openGroup = (opened: SourceSide, target: SourceGroup) => setStep({ side: opened.type, group: target.id, line: target.lines.length === 1 ? target.lines[0].id : undefined });
    const back = () => setStep(line && group && group.lines.length > 1 ? { side: step!.side, group: step!.group } : null);

    const crumbs = data && side && group && (
        <div className="mb-4 flex flex-wrap items-center gap-1.5 text-[13px]">
            <button type="button" onClick={back} className="me-1 flex items-center gap-1 rounded-md px-1.5 py-1 font-medium text-muted hover:bg-hover hover:text-ink">
                <ArrowRight className="size-3.5 ltr:rotate-180" />
                {t('metrics.sources.back')}
            </button>
            <button type="button" onClick={() => setStep(null)} className="text-muted hover:text-ink hover:underline">
                {data.label}
            </button>
            <ChevronRight className="size-3 text-faint rtl:rotate-180" />
            <span className="text-muted">{side.label}</span>
            <ChevronRight className="size-3 text-faint rtl:rotate-180" />
            {line && group.lines.length > 1 ? (
                <button type="button" onClick={() => setStep({ side: side.type, group: group.id })} className="text-muted hover:text-ink hover:underline">
                    {group.name}
                </button>
            ) : (
                <span className={cn(!line && 'font-semibold')}>{group.name}</span>
            )}
            {line && group.lines.length > 1 && (
                <>
                    <ChevronRight className="size-3 text-faint rtl:rotate-180" />
                    <span className="font-semibold">{line.name}</span>
                </>
            )}
        </div>
    );

    const heading = (name: string, amount: string, tone: keyof typeof tones, detail: string) => (
        <div className="mb-3 flex items-end justify-between gap-3 rounded-xl bg-subtle px-4 py-3">
            <div className="min-w-0">
                <p className="truncate text-[15px] font-semibold">{name}</p>
                <p className="text-[12px] text-muted">{detail}</p>
            </div>
            <p className={cn('num shrink-0 text-[18px] font-bold', tones[tone].text)}>
                {amount} <span className="text-[11px] font-medium text-faint">{data?.currency}</span>
            </p>
        </div>
    );

    return (
        <Modal open={open} onClose={close} title={data?.label ?? t('metrics.sources.open')} description={t('metrics.sources.open_details')} size="lg">
            {isLoading || !data ? (
                <div className="space-y-3">
                    <Skeleton className="h-14" />
                    <Skeleton className="h-24" />
                    <Skeleton className="h-10" />
                </div>
            ) : side && group && line ? (
                <>
                    {crumbs}
                    {heading(line.name, line.amount, side.type, `${side.count_label}: ${line.count}`)}
                    <RowList endpoint={endpoint} query={query} step={{ side: side.type, group: group.id, line: line.id }} tone={side.type} />
                </>
            ) : side && group ? (
                <>
                    {crumbs}
                    {heading(group.name, group.amount, side.type, side.label)}
                    <div className="-mx-3">
                        {group.lines.map((item) => (
                            <ShareRow
                                key={item.id}
                                name={item.name}
                                amount={item.amount}
                                share={shareOf(item.raw, group.raw)}
                                tone={side.type}
                                badge={<CountBadge count={item.count} label={side.count_label} />}
                                onClick={() => setStep({ side: side.type, group: group.id, line: item.id })}
                            />
                        ))}
                    </div>
                </>
            ) : (
                <div className="space-y-4">
                    <p className="rounded-xl bg-accent-soft/60 px-4 py-3 text-[14px] leading-7">{data.summary}</p>
                    <Flow sources={data} />
                    <div className="grid gap-4 md:grid-cols-2">
                        {data.sides.map((item) => (
                            <section key={item.type}>
                                <div className="mb-1 flex min-h-7 items-center justify-between gap-2 px-1 text-[12.5px] font-semibold text-muted">
                                    <span className="flex items-center gap-2">
                                        <span className={cn('size-2 rounded-full', tones[item.type].dot)} />
                                        {item.label}
                                    </span>
                                    {item.link && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                close();
                                                navigate(item.link!.path);
                                            }}
                                            className="flex items-center gap-1 rounded-md px-1.5 py-1 text-[12px] font-medium text-accent hover:bg-accent-soft"
                                        >
                                            <FileBarChart className="size-3.5" />
                                            {item.link.label}
                                        </button>
                                    )}
                                </div>
                                {item.groups.length === 0 && <p className="px-1 py-3 text-[13px] text-muted">{t('metrics.sources.empty')}</p>}
                                <div className="-mx-2">
                                    {item.groups.map((target) => (
                                        <ShareRow
                                            key={target.id}
                                            name={target.name}
                                            amount={target.amount}
                                            share={shareOf(target.raw, item.raw)}
                                            tone={item.type}
                                            badge={<CountBadge count={target.count} label={item.count_label} />}
                                            onClick={target.opens ? () => openGroup(item, target) : undefined}
                                        />
                                    ))}
                                </div>
                            </section>
                        ))}
                    </div>
                    {data.note && <p className="border-t border-line pt-3 text-[12.5px] leading-6 text-muted">{data.note}</p>}
                </div>
            )}
        </Modal>
    );
}

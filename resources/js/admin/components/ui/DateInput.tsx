import { useEffect, useLayoutEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { createPortal } from 'react-dom';
import { CalendarDays, ChevronLeft, ChevronRight } from 'lucide-react';
import { cn } from '../../lib/format';
import { useI18n } from '../../lib/i18n';
import { controlClass } from './Field';

/** The week starts on Saturday, as it does in Iraq, in every language. Friday, the day off, is marked. */
const WEEK_STARTS_ON = 6;
const FRIDAY = 5;
const PANEL_WIDTH = 296;

interface Day {
    year: number;
    /** 0 for January. */
    month: number;
    day: number;
}

const pad = (value: number) => String(value).padStart(2, '0');
const iso = (year: number, month: number, day: number) => `${year}-${pad(month + 1)}-${pad(day)}`;
const fromDate = (date: Date) => iso(date.getFullYear(), date.getMonth(), date.getDate());
const todayIso = () => fromDate(new Date());

function parse(value: string | null | undefined): Day | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value ?? '');
    return match
        ? {
              year: Number(match[1]),
              month: Number(match[2]) - 1,
              day: Number(match[3]),
          }
        : null;
}

function shiftDays(value: string, days: number): string {
    const day = parse(value) as Day;
    return fromDate(new Date(day.year, day.month, day.day + days));
}

/** The same day in another month, or that month's last day when it is shorter. */
function shiftMonths(value: string, months: number): string {
    const day = parse(value) as Day;
    const first = new Date(day.year, day.month + months, 1);
    const last = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
    return iso(first.getFullYear(), first.getMonth(), Math.min(day.day, last));
}

/** Arabic takes the names used in Iraq (تشرين الثاني, not نوفمبر); the numbers are always written by the app, in English digits. */
const intlLocale = (locale: string) => (locale === 'ar' ? 'ar-IQ' : locale.replace('_', '-'));

function monthNames(locale: string): string[] {
    const format = new Intl.DateTimeFormat(intlLocale(locale), {
        month: 'long',
        timeZone: 'UTC',
    });
    return Array.from({ length: 12 }, (_, month) => format.format(new Date(Date.UTC(2024, month, 1))));
}

/** The names of the days from Saturday: 6 January 2024 was a Saturday. */
function weekdayNames(locale: string): string[] {
    const format = new Intl.DateTimeFormat(intlLocale(locale), {
        weekday: locale === 'en' ? 'short' : 'narrow',
        timeZone: 'UTC',
    });
    return Array.from({ length: 7 }, (_, index) => format.format(new Date(Date.UTC(2024, 0, 6 + index))));
}

/** A date as a person reads it: "29 تشرين الثاني 2026", "29 November 2026", "2026年11月29日". */
function spoken(value: string, locale: string, months: string[]): string {
    const day = parse(value);
    if (!day) return '';
    return locale === 'zh_CN' ? `${day.year}年${day.month + 1}月${day.day}日` : `${day.day} ${months[day.month]} ${day.year}`;
}

export interface DateInputProps {
    /** The date as YYYY-MM-DD, or empty. */
    value: string | null | undefined;
    onChange: (value: string) => void;
    id?: string;
    min?: string;
    max?: string;
    invalid?: boolean;
    disabled?: boolean;
    /** A required date has no clear button. */
    required?: boolean;
    placeholder?: string;
    className?: string;
    title?: string;
    'aria-label'?: string;
}

/**
 * The app's own date field: it shows the date in words of the reader's language, and opens a calendar that floats above the page,
 * so a card or a window that clips its content never hides it. The calendar follows the page direction, starts the week on Saturday,
 * marks today, the chosen day and Fridays, keeps to the min and max, and goes month by month or straight to a month of any year.
 * The keyboard moves by day with the arrows, by month with Page Up and Page Down, chooses with Enter, and closes with Escape.
 */
export function DateInput({ value, onChange, id, min, max, invalid, disabled, required, placeholder, className, title, 'aria-label': ariaLabel }: DateInputProps) {
    const { locale, dir, t } = useI18n();
    const months = useMemo(() => monthNames(locale), [locale]);
    const weekdays = useMemo(() => weekdayNames(locale), [locale]);
    const ref = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const [open, setOpen] = useState(false);
    const [rect, setRect] = useState<DOMRect | null>(null);
    const [choosingMonth, setChoosingMonth] = useState(false);
    const today = todayIso();
    const allowed = (day: string) => (!min || day >= min) && (!max || day <= max);
    const startingDay = () => (value && parse(value) ? value : max && today > max ? max : min && today < min ? min : today);
    const [focused, setFocused] = useState(startingDay);
    const shown = parse(focused) as Day;

    const openPanel = () => {
        if (disabled) return;
        setFocused(startingDay());
        setChoosingMonth(false);
        setOpen(true);
    };

    const close = () => {
        setOpen(false);
        triggerRef.current?.focus();
    };

    const choose = (day: string) => {
        if (!allowed(day)) return;
        onChange(day);
        close();
    };

    useLayoutEffect(() => {
        if (!open) return;
        const place = () => setRect(ref.current?.getBoundingClientRect() ?? null);
        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);
        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open]);

    useEffect(() => {
        if (!open) return;
        const onDown = (event: MouseEvent) => {
            if (!ref.current?.contains(event.target as Node) && !panelRef.current?.contains(event.target as Node)) setOpen(false);
        };
        const onKey = (event: globalThis.KeyboardEvent) => {
            if (event.key === 'Escape') close();
        };
        document.addEventListener('mousedown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    useEffect(() => {
        if (open && !choosingMonth) panelRef.current?.querySelector<HTMLButtonElement>(`[data-day="${focused}"]`)?.focus();
    }, [open, choosingMonth, focused]);

    const onGridKey = (event: KeyboardEvent<HTMLDivElement>) => {
        const forward = dir === 'rtl' ? -1 : 1;
        const moves: Record<string, () => string> = {
            ArrowRight: () => shiftDays(focused, forward),
            ArrowLeft: () => shiftDays(focused, -forward),
            ArrowDown: () => shiftDays(focused, 7),
            ArrowUp: () => shiftDays(focused, -7),
            PageDown: () => shiftMonths(focused, 1),
            PageUp: () => shiftMonths(focused, -1),
        };
        if (moves[event.key]) {
            event.preventDefault();
            setFocused(moves[event.key]());
        } else if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            choose(focused);
        }
    };

    const first = new Date(shown.year, shown.month, 1);
    const offset = (first.getDay() - WEEK_STARTS_ON + 7) % 7;
    const cells = Array.from({ length: 42 }, (_, index) => {
        const date = new Date(shown.year, shown.month, 1 - offset + index);
        return {
            value: fromDate(date),
            day: date.getDate(),
            inMonth: date.getMonth() === shown.month,
            isFriday: date.getDay() === FRIDAY,
        };
    });
    const monthAllowed = (month: number) => {
        const firstDay = iso(shown.year, month, 1);
        const lastDay = iso(shown.year, month, new Date(shown.year, month + 1, 0).getDate());
        return (!min || lastDay >= min) && (!max || firstDay <= max);
    };
    const arrow = 'rounded-lg p-1.5 text-muted transition-colors hover:bg-hover hover:text-ink';

    const panel = rect && (
        <div
            ref={panelRef}
            dir={dir}
            role="dialog"
            aria-label={ariaLabel ?? t('admin.date_picker.choose')}
            style={(() => {
                const below = window.innerHeight - rect.bottom > 380 || rect.top < 380;
                const fromStart = dir === 'rtl' ? Math.max(8, window.innerWidth - rect.right) : Math.max(8, rect.left);
                const edge = Math.min(fromStart, window.innerWidth - PANEL_WIDTH - 8);
                return {
                    position: 'fixed' as const,
                    width: PANEL_WIDTH,
                    top: below ? rect.bottom + 6 : undefined,
                    bottom: below ? undefined : window.innerHeight - rect.top + 6,
                    left: dir === 'rtl' ? undefined : edge,
                    right: dir === 'rtl' ? edge : undefined,
                };
            })()}
            className="animate-in z-[60] rounded-xl border border-line bg-surface p-3 shadow-[var(--shadow-pop)]"
        >
            <div className="mb-2 flex items-center justify-between gap-1">
                <button
                    type="button"
                    className={arrow}
                    aria-label={t(choosingMonth ? 'admin.date_picker.previous_year' : 'admin.date_picker.previous_month')}
                    onClick={() => setFocused(shiftMonths(focused, choosingMonth ? -12 : -1))}
                >
                    <ChevronLeft className="size-4 rtl:rotate-180" />
                </button>
                <button
                    type="button"
                    onClick={() => setChoosingMonth(!choosingMonth)}
                    aria-label={t('admin.date_picker.months')}
                    className="rounded-lg px-2.5 py-1 text-sm font-semibold text-ink transition-colors hover:bg-hover"
                >
                    {choosingMonth ? shown.year : `${months[shown.month]} ${shown.year}`}
                </button>
                <button
                    type="button"
                    className={arrow}
                    aria-label={t(choosingMonth ? 'admin.date_picker.next_year' : 'admin.date_picker.next_month')}
                    onClick={() => setFocused(shiftMonths(focused, choosingMonth ? 12 : 1))}
                >
                    <ChevronRight className="size-4 rtl:rotate-180" />
                </button>
            </div>

            {choosingMonth ? (
                <div className="grid grid-cols-3 gap-1.5">
                    {months.map((name, month) => {
                        const isChosen = value?.slice(0, 7) === iso(shown.year, month, 1).slice(0, 7);
                        const isCurrent = today.slice(0, 7) === iso(shown.year, month, 1).slice(0, 7);
                        return (
                            <button
                                key={name}
                                type="button"
                                disabled={!monthAllowed(month)}
                                onClick={() => {
                                    setFocused(shiftMonths(focused, month - shown.month));
                                    setChoosingMonth(false);
                                }}
                                className={cn(
                                    'rounded-lg border px-1 py-2 text-[13px] transition-colors disabled:cursor-not-allowed disabled:opacity-30',
                                    isChosen ? 'border-accent bg-accent text-white' : isCurrent ? 'border-dashed border-accent text-ink hover:bg-hover' : 'border-transparent text-ink hover:bg-hover',
                                )}
                            >
                                {name}
                            </button>
                        );
                    })}
                </div>
            ) : (
                <div role="grid" onKeyDown={onGridKey}>
                    <div className="mb-1 grid grid-cols-7 text-center text-[11px] font-medium text-muted">
                        {weekdays.map((name, index) => (
                            <span key={name + index} className={cn('py-1', index === (FRIDAY - WEEK_STARTS_ON + 7) % 7 && 'text-danger/80')}>
                                {name}
                            </span>
                        ))}
                    </div>
                    <div className="grid grid-cols-7 gap-0.5">
                        {cells.map((cell) => {
                            const isChosen = cell.value === value;
                            const isToday = cell.value === today;
                            return (
                                <button
                                    key={cell.value}
                                    type="button"
                                    data-day={cell.value}
                                    tabIndex={cell.value === focused ? 0 : -1}
                                    disabled={!allowed(cell.value)}
                                    aria-pressed={isChosen}
                                    aria-current={isToday ? 'date' : undefined}
                                    onClick={() => choose(cell.value)}
                                    onFocus={() => setFocused(cell.value)}
                                    className={cn(
                                        'flex h-9 items-center justify-center rounded-lg text-[13px] tabular-nums transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent disabled:cursor-not-allowed disabled:opacity-30',
                                        isChosen
                                            ? 'bg-accent font-semibold text-white'
                                            : cn(
                                                  'hover:bg-hover',
                                                  isToday && 'font-semibold text-accent ring-1 ring-accent ring-inset',
                                                  !isToday && (cell.inMonth ? (cell.isFriday ? 'text-danger/80' : 'text-ink') : 'text-faint'),
                                              ),
                                    )}
                                >
                                    {cell.day}
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}

            <div className="mt-2 flex items-center justify-between border-t border-line pt-2">
                <button
                    type="button"
                    disabled={!allowed(today)}
                    onClick={() => choose(today)}
                    className="rounded-lg px-2.5 py-1 text-[13px] font-medium text-accent transition-colors hover:bg-hover disabled:opacity-30"
                >
                    {t('admin.date_picker.today')}
                </button>
                {!required && value && (
                    <button
                        type="button"
                        onClick={() => {
                            onChange('');
                            close();
                        }}
                        className="rounded-lg px-2.5 py-1 text-[13px] text-muted transition-colors hover:bg-hover hover:text-danger"
                    >
                        {t('admin.date_picker.clear')}
                    </button>
                )}
            </div>
        </div>
    );

    return (
        <div ref={ref} className={cn('relative', className?.match(/(^|\s)w-/) ? '' : 'w-full', className?.match(/(^|\s)w-\S+/)?.[0])}>
            <button
                ref={triggerRef}
                id={id}
                type="button"
                disabled={disabled}
                aria-invalid={invalid || undefined}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-label={ariaLabel}
                title={title}
                onClick={() => (open ? setOpen(false) : openPanel())}
                onKeyDown={(event) => {
                    if (event.key === 'ArrowDown' && !open) {
                        event.preventDefault();
                        openPanel();
                    }
                }}
                className={cn(controlClass, 'flex h-9 w-full min-w-40 items-center gap-2 text-start', className?.replace(/(^|\s)w-\S+/g, ''))}
            >
                <CalendarDays className="size-4 shrink-0 text-muted" />
                <span className={cn('min-w-0 flex-1 truncate', !value && 'text-faint')}>{value ? spoken(value, locale, months) : (placeholder ?? t('admin.date_picker.choose'))}</span>
            </button>
            {open && panel && createPortal(panel, ref.current?.closest('dialog') ?? document.body)}
        </div>
    );
}

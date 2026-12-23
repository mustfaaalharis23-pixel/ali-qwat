/**
 * Numbers, money, and dates as the application writes them: always in English digits, whatever the language,
 * with thousands separators and at most two decimals. Money is in US dollars unless another currency is given.
 */
const numberFormat = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 });

export function number(value: number | string | null | undefined, maxDecimals = 2): string {
    if (value === null || value === undefined || value === '') return '—';
    const parsed = typeof value === 'string' ? Number(value) : value;
    if (Number.isNaN(parsed)) return String(value);
    return maxDecimals === 2 ? numberFormat.format(parsed) : new Intl.NumberFormat('en-US', { maximumFractionDigits: maxDecimals }).format(parsed);
}

/** A percentage to one decimal, as the server rounds it: 47.4%. Nothing shows as a dash. */
export function percent(value: number | null | undefined): string {
    if (value === null || value === undefined || Number.isNaN(value)) return '—';
    return `${number(value, 1)}%`;
}

/** The part as a percentage of its whole, to one decimal, the same way the server works it out; nothing of nothing is 0. */
export function percentOf(part: number, whole: number): number {
    return whole <= 0 ? 0 : Math.round((part / whole) * 1000) / 10;
}

/** The currency as the reader writes it: Iraqi dinar is د.ع in Arabic and IQD otherwise; dollars and yuan keep their signs. */
function currencyLabel(currency: string): string {
    if (currency === 'IQD') return document.documentElement.lang === 'ar' ? 'د.ع' : 'IQD';
    return currency === 'USD' ? '$' : currency === 'CNY' ? '¥' : currency;
}

const centsFormat = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** An amount of dollars to the cent: a whole amount has no decimals, and any other has two. */
export function cents(value: number | string | null | undefined): string {
    if (value === null || value === undefined || value === '') return '—';
    const parsed = typeof value === 'string' ? Number(value) : value;
    if (Number.isNaN(parsed)) return String(value);
    const rounded = Math.round(parsed * 100) / 100;
    return Number.isInteger(rounded) ? number(rounded, 0) : centsFormat.format(rounded);
}

export function money(value: number | string | null | undefined, currency: 'IQD' | 'USD' | 'CNY' | string = 'USD'): string {
    if (value === null || value === undefined || value === '') return '—';
    const label = currencyLabel(currency);
    if (currency === 'USD') return `${label}${cents(value)}`;
    return currency === 'CNY' ? `${label}${number(value)}` : `${number(value)} ${label}`;
}

export function date(value: string | null | undefined): string {
    if (!value) return '—';
    return value.slice(0, 10);
}

export function dateTime(value: string | null | undefined): string {
    if (!value) return '—';
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) return value;
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${parsed.getFullYear()}-${pad(parsed.getMonth() + 1)}-${pad(parsed.getDate())} ${pad(parsed.getHours())}:${pad(parsed.getMinutes())}`;
}

export function cn(...classes: (string | false | null | undefined)[]): string {
    return classes.filter(Boolean).join(' ');
}

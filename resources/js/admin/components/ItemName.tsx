import type { ReactNode } from 'react';
import { Link } from 'react-router';
import { ImageOff } from 'lucide-react';
import { cn, money, number, percent } from '../lib/format';

/**
 * The item's picture, small, as it sits beside the item's name: a name alone is hard to rely on, so wherever an item is shown
 * by name its picture is beside it. An item without a picture keeps the same place with a quiet sign.
 */
export function ItemPicture({ url, className }: { url: string | null | undefined; className?: string }) {
    const frame = cn('size-8 shrink-0 rounded-md ring-1 ring-line', className);

    return url ? (
        <img src={url} alt="" loading="lazy" className={cn(frame, 'bg-subtle object-cover')} />
    ) : (
        <span className={cn(frame, 'flex items-center justify-center bg-subtle text-faint')}>
            <ImageOff className="size-3.5" />
        </span>
    );
}

/** The item's picture and its name side by side, with an optional line under the name and an optional link to the item. */
export function ItemName({ name, imageUrl, to, hint, className, pictureClassName }: { name: ReactNode; imageUrl: string | null | undefined; to?: string; hint?: ReactNode; className?: string; pictureClassName?: string }) {
    const label = to ? (
        <Link to={to} className="truncate font-medium hover:text-accent">
            {name}
        </Link>
    ) : (
        <span className="truncate font-medium">{name}</span>
    );

    return (
        <span className={cn('flex min-w-0 items-center gap-2.5', className)}>
            <ItemPicture url={imageUrl} className={pictureClassName} />
            <span className="flex min-w-0 flex-col">
                {label}
                {hint && <span className="truncate text-xs font-normal text-muted">{hint}</span>}
            </span>
        </span>
    );
}

/**
 * A percentage beside the amount it belongs to, such as the margin beside a profit or the share beside a discount: small and
 * quiet, written left to right so its sign stays in place in Arabic.
 */
export function Share({ value, size = 'sm', className }: { value: number | null | undefined; size?: 'sm' | 'md' | 'lg'; className?: string }) {
    if (value === null || value === undefined) return null;

    return (
        <span dir="ltr" className={cn('font-medium text-muted tabular-nums', size === 'sm' && 'text-[11px]', size === 'md' && 'text-xs', size === 'lg' && 'text-sm tracking-normal', className)}>
            {percent(value)}
        </span>
    );
}

/** A profit with its margin beside it, as the report tables show it: the profit in green and the margin small and quiet. */
export function ProfitCell({ profit, margin, asMoney = false }: { profit: number | null | undefined; margin: number | null | undefined; asMoney?: boolean }) {
    return (
        <span className="inline-flex items-baseline gap-1.5">
            <span className="text-success tabular-nums">{asMoney ? money(profit ?? null) : number(profit)}</span>
            <Share value={margin} />
        </span>
    );
}

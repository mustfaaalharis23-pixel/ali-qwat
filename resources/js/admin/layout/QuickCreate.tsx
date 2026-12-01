import { Link, useNavigate } from 'react-router';
import { Container, PackagePlus, Plus, ReceiptText, ShoppingBag, ShoppingCart, Truck, UserPlus, type LucideIcon } from 'lucide-react';
import { useT } from '../lib/i18n';
import { Menu } from '../components/ui';
import { useNavigation } from './AppLayout';

const ICONS: Record<string, LucideIcon> = {
    order: ShoppingBag,
    purchase_invoice: ShoppingCart,
    general_invoice: ReceiptText,
    customer: UserPlus,
    item: PackagePlus,
    supplier: Truck,
    container: Container,
};

/** Tinted, not solid: each page keeps its own button as the main action. */
const LOOK = 'flex h-8.5 shrink-0 items-center gap-1.5 rounded-lg bg-accent-soft px-2.5 text-[13px] font-medium text-accent transition-colors hover:bg-accent/15';

/**
 * "New": what staff start most, from any page. The server lists only what this user may open;
 * with nothing to offer it is not there at all, and with one thing it goes straight there.
 */
export function QuickCreate({ compact = false }: { compact?: boolean }) {
    const t = useT();
    const navigate = useNavigate();
    const { data } = useNavigation();
    const actions = data?.quick_create ?? [];
    const textClass = compact ? 'hidden sm:inline' : undefined;

    if (actions.length === 0) return null;

    if (actions.length === 1) {
        const [only] = actions;
        const Icon = ICONS[only.key] ?? Plus;
        return (
            <Link to={only.path} className={LOOK} aria-label={only.label}>
                <Icon className="size-4" />
                <span className={textClass}>{compact ? only.label : t('admin.quick_create.open')}</span>
            </Link>
        );
    }

    return (
        <Menu
            trigger={(toggle, open) => (
                <button type="button" onClick={toggle} className={LOOK} aria-label={t('admin.quick_create.title')} aria-expanded={open}>
                    <Plus className="size-4" />
                    <span className={textClass}>{t('admin.quick_create.open')}</span>
                </button>
            )}
            items={[
                { heading: true, label: t('admin.quick_create.title') },
                { divider: true, label: '' },
                ...actions.map((action) => {
                    const Icon = ICONS[action.key] ?? Plus;
                    return { label: action.label, icon: <Icon className="size-4 text-muted" />, onSelect: () => navigate(action.path) };
                }),
            ]}
        />
    );
}

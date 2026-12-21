import { createContext, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useNavigate, useParams } from 'react-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
    ArrowDownRight,
    ArrowUpRight,
    Archive,
    Banknote,
    BookmarkPlus,
    Box,
    Calculator,
    Check,
    ChevronDown,
    CircleAlert,
    CircleCheck,
    CircleX,
    Clock,
    DollarSign,
    FileText,
    Grid2x2,
    Info,
    Package,
    Palette,
    Pencil,
    Plus,
    Receipt,
    Scale,
    Store,
    Tag,
    Trash2,
    TriangleAlert,
    Truck,
    X,
} from 'lucide-react';
import { api, ApiError } from '../../lib/api';
import { cn, number } from '../../lib/format';
import { useCreateAnother, useForm, useSave } from '../../lib/form';
import { useT } from '../../lib/i18n';
import { CreateAnotherButton } from '../../components/CreateAnotherButton';
import { InfoButton } from '../../components/MetricCard';
import { QuickCreate } from '../../components/QuickCreate';
import { useSession } from '../../lib/session';
import { Badge, Button, Card, CardBody, CardHeader, ConfirmDialog, DateInput, Field, Input, Menu, Modal, PageSpinner, Textarea, toast, type Tone } from '../../components/ui';
import { PageHeader } from '../../components/PageHeader';
import { SearchSelect, type SearchOption } from '../../components/SearchSelect';
import { QueryError } from '../../pages/NotFound';
import { dinars, dollars, errorsUnder, SHOW_DINARS, Facts, FileField, toNumber, UnitInput, yuan, type EnumValue, type Fact } from './shared';
import { EntryChoice, ExcelImport, type ImportedCarton, type ImportedLine } from './ExcelImport';
import type { InlineCreateAbilities, PageAbilities, PurchaseInvoice } from './PurchaseInvoicePage';

const DOZEN = 12;
/** The dinar rate is hidden from the form, so an invoice without one is sent with this. */
const DEFAULT_DINAR_RATE = 170;
const MIN_DINAR_RATE = 100;
const MAX_DINAR_RATE = 300;
const CBM_DECIMALS = 3;

type EntryUnit = 'packets' | 'dozens';

/** How the lines' colors are entered for the whole invoice: color by color, or only by choosing a ready set, one set a line. */
type ColorEntry = 'free' | 'sets';
/** The invoice category of sunglasses: its lines have no powers, so the form hides them and sends none. Matched by its name. */
const NO_POWERS_CATEGORY = 'شمسي';

/** Whether the invoice's category is one whose lines take powers. */
const takesPowers = (categoryLabel: string | null) => categoryLabel?.trim() !== NO_POWERS_CATEGORY;

/** This browser remembers the last way of entering colors, so the next invoice opens the same way. */
const COLOR_ENTRY_KEY = 'waqt:purchase-color-entry';

function rememberedColorEntry(): ColorEntry {
    try {
        return window.localStorage.getItem(COLOR_ENTRY_KEY) === 'sets' ? 'sets' : 'free';
    } catch {
        return 'free';
    }
}

/** Which choices the form may add from inside it (a color, a color set, a category, a lens power), as the server says; nothing until it does. */
const InlineCreate = createContext<InlineCreateAbilities>({ colors: false, color_sets: false, invoice_categories: false, lens_powers: false });

/** A ready color set as the line's picker offers it, with the colors it writes in the line. */
interface ColorSetOption extends SearchOption {
    colors: { color_id: number; color: string; pieces: number }[];
}

/** The pieces a set fills a packet with: the sum of its colors' pieces. */
const setPieces = (set: ColorSetOption) => set.colors.reduce((sum, color) => sum + color.pieces, 0);

/** Whether the line's colors are exactly the set's: the same colors, each with the same pieces. */
const isMixOf = (colors: { color_id: number | null; pieces: string }[], set: ColorSetOption) =>
    colors.length === set.colors.length && set.colors.every((color) => colors.some((row) => row.color_id === color.color_id && Math.abs(toNumber(row.pieces) - color.pieces) <= 0.0001));

interface ColorRow {
    key: string;
    id?: number;
    color_id: number | null;
    color_label?: string | null;
    pieces: string;
}

interface GroupRow {
    key: string;
    id?: number;
    lens_power_id: number | null;
    lens_power_label?: string | null;
    unmatched_power?: boolean;
    boxes_count: string;
}

interface LineState {
    key: string;
    id?: number;
    source_rows?: string;
    specific_description_id: number | null;
    description_label?: string | null;
    entry_unit: EntryUnit;
    boxes_count: string;
    sets: string;
    pieces_per_packet: string;
    item_packet: number | null;
    /** The packing of the line's own cartons; a line in a shared carton takes that carton's instead. */
    boxes_per_carton: string;
    carton_cbm: string;
    /** The number of the shared carton the line is in, which holds other items too, or null when it has its own cartons. */
    shared_carton_number: number | null;
    unit_cost: string;
    colors: ColorRow[];
    groups: GroupRow[];
    /** By sets, the set this line was added for: it shows under that set, and its item takes the set when it is chosen. */
    planned_set?: ColorSetOption | null;
}

/** One carton that holds several lines, written once on the invoice: the lines in it choose it by its number. */
interface SharedCartonState {
    key: string;
    number: number;
    boxes_per_carton: string;
    carton_cbm: string;
}

/** A shared carton with what is in it: the packets of its lines, and the room left (below zero when it has too many). */
interface FilledSharedCarton extends SharedCartonState {
    packets: number;
    lines: number;
    left: number;
}

interface FormValues extends Record<string, unknown> {
    supplier_id: number | null;
    supplier_label: string | null;
    invoice_category_id: number | null;
    category_label: string | null;
    date: string;
    exchange_rate: string;
    exchange_rate_source: EnumValue | null;
    exchange_rate_source_url: string | null;
    dinar_rate: string;
    cbm_price: string;
    shared_cartons: SharedCartonState[];
    items: LineState[];
    initial_payment: string;
    images: { path: string; url: string }[];
    notes: string;
}

interface CreateDefaults {
    date: string;
    dinar_rate: number;
    exchange_rate: number | null;
    exchange_rate_source: EnumValue;
    exchange_rate_source_url: string | null;
    bank_answered: boolean;
    can_change_exchange_rate: boolean;
    yuan_box: number;
    can_view_cost_price: boolean;
    can_create_options: InlineCreateAbilities;
}

interface ItemFacts {
    item_id: number;
    pieces_per_packet: number | null;
    available_quantity: number;
    incoming_quantity: number;
    sale_price: number;
    cost_price: number | null;
}

let nextKey = 1;
const newKey = () => `k${nextKey++}`;
/** A number as the form shows it, without the float noise of the database (6.6739999999999995 is 6.674). */
const text = (value: number | null | undefined) => (value === null || value === undefined ? '' : String(Number(Number(value).toFixed(6))));

const emptyLine = (): LineState => ({
    key: newKey(),
    specific_description_id: null,
    entry_unit: 'packets',
    boxes_count: '',
    sets: '',
    pieces_per_packet: '',
    item_packet: null,
    boxes_per_carton: '',
    carton_cbm: '',
    shared_carton_number: null,
    unit_cost: '',
    colors: [],
    groups: [],
});

/** A line nothing was typed in yet, like the one a new invoice starts with. */
const isEmptyLine = (line: LineState) =>
    line.id === undefined && line.source_rows === undefined && line.specific_description_id === null && line.boxes_count === '' && line.sets === ''
    && line.pieces_per_packet === '' && line.boxes_per_carton === '' && line.carton_cbm === '' && line.shared_carton_number == null && line.unit_cost === '' && line.colors.length === 0 && line.groups.length === 0;

/** By sets, a line nothing was typed in and no set was started for: it is not shown and not sent. */
const isUntouched = (line: LineState) => isEmptyLine(line) && !line.planned_set;

/** The dozens that packets of a packet make, or empty without both. */
function setsOf(packets: unknown, packet: unknown): string {
    const p = toNumber(packets);
    const size = toNumber(packet);
    return p > 0 && size > 0 ? String(Math.round(((p * size) / DOZEN) * 100) / 100) : '';
}

/** The packets that dozens make in a packet, whole when they are, or null without both. */
function packetsOf(sets: unknown, packet: unknown): number | null {
    const s = toNumber(sets);
    const size = toNumber(packet);
    if (s <= 0 || size <= 0) return null;
    const packets = (s * DOZEN) / size;
    return Math.abs(packets - Math.round(packets)) <= 0.0001 ? Math.round(packets) : Math.round(packets * 100) / 100;
}

/** Writes the quantity that is not typed from the one that is, as the panel's form does. */
function syncQuantity(line: LineState): LineState {
    if (line.entry_unit === 'dozens') {
        const packets = packetsOf(line.sets, line.pieces_per_packet);
        return packets === null ? line : { ...line, boxes_count: String(packets) };
    }
    return { ...line, sets: setsOf(line.boxes_count, line.pieces_per_packet) };
}

const lineTotal = (line: LineState) => Math.round(toNumber(line.boxes_count) * toNumber(line.pieces_per_packet) * toNumber(line.unit_cost) * 100) / 100;
type Packed = Pick<FormValues, 'items' | 'shared_cartons'>;

/** The invoice's shared cartons with what is in each, in the order of their numbers. */
const filledSharedCartons = ({ items, shared_cartons }: Packed): FilledSharedCarton[] =>
    [...shared_cartons]
        .sort((one, other) => one.number - other.number)
        .map((carton) => {
            const lines = items.filter((line) => line.shared_carton_number === carton.number);
            const packets = lines.reduce((sum, line) => sum + toNumber(line.boxes_count), 0);
            return { ...carton, packets, lines: lines.length, left: toNumber(carton.boxes_per_carton) - packets };
        });
const isOverfilled = (carton: FilledSharedCarton) => toNumber(carton.boxes_per_carton) > 0 && carton.left < -0.0001;
/** The first number no shared carton of these has. */
const freeCartonNumber = (cartons: { number: number }[]) => {
    let free = 1;
    while (cartons.some((carton) => carton.number === free)) free++;
    return free;
};

/**
 * The line's cartons, or null when they are not typed yet: a partly filled carton counts as a whole one. A line in a shared carton
 * carries its part of it, its packets out of all the packets in it, so the lines together carry the whole carton with its empty space.
 */
const cartonsOf = (line: LineState, invoice: Packed) => {
    if (line.boxes_count === '') return null;
    if (line.shared_carton_number != null) {
        const packets = filledSharedCartons(invoice).find((carton) => carton.number === line.shared_carton_number)?.packets ?? 0;
        return packets > 0 ? toNumber(line.boxes_count) / packets : null;
    }
    return toNumber(line.boxes_per_carton) <= 0 ? null : Math.ceil(toNumber(line.boxes_count) / toNumber(line.boxes_per_carton));
};
const lineCbm = (line: LineState, invoice: Packed) => {
    const carton = line.shared_carton_number == null ? line : invoice.shared_cartons.find((other) => other.number === line.shared_carton_number);
    return (cartonsOf(line, invoice) ?? 0) * toNumber(carton?.carton_cbm);
};
const dinarsPerDollar = (rate: unknown) => (toNumber(rate) > 0 ? (toNumber(rate) * 1000) / 100 : null);

function useFact() {
    const t = useT();
    return (name: string, value: number | null, tone: Tone, icon?: ReactNode, decimals = 2, replace: Record<string, string> = {}): Fact => ({
        text: t(`filament/resources/purchase_invoice.facts.${name}`, { value: value === null ? '—' : number(value, decimals), ...replace }),
        hint: t(`filament/resources/purchase_invoice.facts_hints.${name}`),
        tone,
        icon,
    });
}

/** What is left as a chip: still left in amber, nothing left in green, too many in red. */
function useLeftFact() {
    const fact = useFact();
    return (left: number, of: 'packets' | 'colors', total?: number): Fact => {
        if (left > 0.0001 && total !== undefined) return fact(`${of}_left_of`, left, 'warning', <CircleAlert className="size-3" />, 2, { total: number(total) });
        if (left > 0.0001) return fact(`${of}_left`, left, 'warning', <CircleAlert className="size-3" />);
        if (left < -0.0001) return fact(`${of}_over`, -left, 'danger', <CircleX className="size-3" />);
        return fact(`${of}_full`, null, 'success', <CircleCheck className="size-3" />);
    };
}

/** The modal that adds a group of a line (or edits one): its power and its packets, with what is left of the line's packets. */
function GroupModal({ line, group, onSave, onClose }: { line: LineState; group: GroupRow | null; onSave: (group: GroupRow, another: boolean) => void; onClose: () => void }) {
    const t = useT();
    const leftFact = useLeftFact();
    const canCreate = useContext(InlineCreate);
    const [powerId, setPowerId] = useState<number | null>(group?.lens_power_id ?? null);
    const [powerLabel, setPowerLabel] = useState<string | null>(group?.lens_power_label ?? null);
    const [packets, setPackets] = useState(group?.boxes_count ?? '');
    const [powerError, setPowerError] = useState<string | undefined>();
    const [error, setError] = useState<string | undefined>();
    const total = toNumber(line.boxes_count);
    const left = Math.max(0, total - line.groups.filter((other) => other.key !== group?.key).reduce((sum, other) => sum + toNumber(other.boxes_count), 0));

    const submit = (another: boolean) => {
        const value = toNumber(packets);
        if (group?.unmatched_power && powerId === null) return setPowerError(t('admin/purchases.excel.choose_power', { power: group.lens_power_label ?? '' }));
        if (total <= 0) return setError(t('invoices.validation.line_quantity_first'));
        if (value <= 0 || !Number.isInteger(value)) return setError(t('invoices.validation.must_be_whole', { attribute: t('filament/resources/invoice_item.fields.boxes_count') }));
        if (value > left + 0.0001) return setError(t('invoices.validation.group_more_than_left', { left: number(left) }));
        onSave({ key: group?.key ?? newKey(), id: group?.id, lens_power_id: powerId, lens_power_label: powerLabel, boxes_count: String(value) }, another);
        if (another) {
            setPowerId(null);
            setPowerLabel(null);
            setPackets('');
            setError(undefined);
        }
    };

    return (
        <Modal
            open
            onClose={onClose}
            size="md"
            title={t(`filament/resources/purchase_invoice.actions.${group ? 'edit_group' : 'add_group'}`)}
            footer={
                <>
                    <Button onClick={onClose}>{t('admin.actions.cancel')}</Button>
                    {!group && <Button onClick={() => submit(true)}>{t('filament/resources/purchase_invoice.actions.save_group_and_add_more')}</Button>}
                    <Button variant="primary" onClick={() => submit(false)}>
                        {t('filament/resources/purchase_invoice.actions.save_group')}
                    </Button>
                </>
            }
        >
            <form
                className="grid gap-4 sm:grid-cols-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    submit(false);
                }}
            >
                <Field label={t('filament/resources/invoice_item.fields.lens_power_id')} error={powerError} required={group?.unmatched_power}>
                    {(id) => (
                        <div className="flex gap-1.5">
                            <div className="min-w-0 flex-1">
                                <SearchSelect
                                    id={id}
                                    endpoint="/purchase-invoices/lens-power-options"
                                    value={powerId}
                                    initialLabel={powerLabel}
                                    placeholder={group?.unmatched_power ? (group.lens_power_label ?? undefined) : t('filament/resources/lens_power.none')}
                                    invalid={Boolean(powerError)}
                                    onChange={(value, option) => {
                                        setPowerId(value === null ? null : Number(value));
                                        setPowerLabel(option?.label ?? null);
                                        setPowerError(undefined);
                                    }}
                                />
                            </div>
                            {canCreate.lens_powers && (
                                <QuickCreate
                                    endpoint="/lens-powers"
                                    field="value"
                                    numeric
                                    title={t('admin/purchases.form.new_lens_power')}
                                    label={t('filament/resources/lens_power.fields.value')}
                                    optionLabel={(record) => String(Math.round(Number(record.value) * 100))}
                                    onCreated={(option) => {
                                        setPowerId(option.value);
                                        setPowerLabel(option.label);
                                        setPowerError(undefined);
                                    }}
                                />
                            )}
                        </div>
                    )}
                </Field>
                <Field label={t('filament/resources/invoice_item.fields.boxes_count')} error={error} required hint={<Facts facts={[leftFact(left - toNumber(packets), 'packets', total)]} />}>
                    {(id) => <Input id={id} autoFocus inputMode="numeric" dir="ltr" value={packets} onChange={(event) => setPackets(event.target.value)} invalid={Boolean(error)} />}
                </Field>
            </form>
        </Modal>
    );
}

/** The packet groups of a line (a power and its packets each), with what is left of its packets and the modal that adds or edits one. */
function GroupsEditor({ line, error, onChange }: { line: LineState; error?: string; onChange: (groups: GroupRow[]) => void }) {
    const t = useT();
    const fact = useFact();
    const leftFact = useLeftFact();
    const [groupModal, setGroupModal] = useState<GroupRow | null | undefined>(undefined);
    const spread = line.groups.reduce((sum, group) => sum + toNumber(group.boxes_count), 0);
    const packets = toNumber(line.boxes_count);

    return (
        <div>
            {line.groups.length > 0 && (
                <div className="mb-2 divide-y divide-line rounded-lg border border-line">
                    {line.groups.map((group) => (
                        <div key={group.key} className="flex items-center justify-between gap-2 px-3 py-2">
                            <span className={cn('font-semibold', group.unmatched_power ? 'text-warning' : !group.lens_power_id && 'text-muted')}>
                                {group.unmatched_power
                                    ? t('admin/purchases.excel.choose_power', { power: group.lens_power_label ?? '' })
                                    : group.lens_power_id ? (group.lens_power_label ?? '—') : t('filament/resources/lens_power.none')}
                            </span>
                            <span className="flex items-center gap-1">
                                <span className="text-sm font-medium">{t('filament/resources/invoice_item.group.packets', { packets: number(group.boxes_count) })}</span>
                                <Button size="sm" variant="ghost" icon={<Pencil className="size-4" />} aria-label={t('filament/resources/purchase_invoice.actions.edit_group')} onClick={() => setGroupModal(group)} />
                                <Button size="sm" variant="ghost" icon={<Trash2 className="size-4" />} aria-label={t('admin.actions.remove')} onClick={() => onChange(line.groups.filter((other) => other.key !== group.key))} />
                            </span>
                        </div>
                    ))}
                </div>
            )}
            <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setGroupModal(null)}>
                {t('filament/resources/purchase_invoice.actions.add_group')}
            </Button>
            <div className="mt-1.5">
                {spread <= 0 || packets <= 0 ? (
                    <p className="text-xs text-muted">{t('filament/resources/purchase_invoice.groups_hint')}</p>
                ) : (
                    <Facts facts={[fact('groups_packets', spread, 'info', <Grid2x2 className="size-3" />, 2, { total: number(packets) }), leftFact(packets - spread, 'packets')]} />
                )}
            </div>
            {error && <p className="mt-1.5 text-xs text-danger">{error}</p>}
            {groupModal !== undefined && (
                <GroupModal
                    line={line}
                    group={groupModal}
                    onClose={() => setGroupModal(undefined)}
                    onSave={(group, another) => {
                        const exists = line.groups.some((other) => other.key === group.key);
                        onChange(exists ? line.groups.map((other) => (other.key === group.key ? group : other)) : [...line.groups, group]);
                        if (!another) setGroupModal(undefined);
                    }}
                />
            )}
        </div>
    );
}

/** The item's facts the form reads when a line chooses it (its packet, stock and costs). */
const itemFactsQuery = (descriptionId: number) => ({
    queryKey: ['purchases', 'line-item', descriptionId],
    queryFn: () => api.get<ItemFacts>(`/purchase-invoices/line-item/${descriptionId}`),
    staleTime: 60_000,
});

/** A ready set's colors as a line's rows; a color the saved line already had keeps its row. */
const colorsOfSet = (line: LineState, set: ColorSetOption): ColorRow[] =>
    set.colors.map((color) => ({
        key: newKey(),
        id: line.colors.find((row) => row.color_id === color.color_id)?.id,
        color_id: color.color_id,
        color_label: color.color,
        pieces: String(color.pieces),
    }));

/** The errors of a line, each message once, for a row that shows them under it. */
const lineMessages = (errors: Record<string, string>, prefix: string) => [...new Set(Object.entries(errors).filter(([key]) => key.startsWith(`${prefix}.`)).map(([, message]) => message))];

/** Where a line's packets are: in its own cartons, in one of the invoice's shared cartons, or in a new one. */
function CartonPicker({ line, cartons, onChoose, className }: { line: LineState; cartons: FilledSharedCarton[]; onChoose: (carton: number | 'new' | null) => void; className?: string }) {
    const t = useT();
    const key = (name: string, replace = {}) => t(`filament/resources/purchase_invoice.shared_cartons.${name}`, replace);
    const chosen = line.shared_carton_number ?? null;
    const mark = (isChosen: boolean) => <Check className={cn('size-3.5 text-accent', !isChosen && 'invisible')} />;

    return (
        <Menu
            trigger={(toggle) => (
                <button
                    type="button"
                    onClick={toggle}
                    aria-label={key('choose')}
                    className={cn(
                        'inline-flex h-9 items-center justify-between gap-2 rounded-lg border px-2.5 text-[13px] font-medium whitespace-nowrap',
                        chosen === null ? 'border-line bg-surface text-muted hover:text-ink' : 'border-accent/40 bg-accent-soft text-accent',
                        className,
                    )}
                >
                    {chosen === null ? key('own') : key('name', { number: number(chosen) })}
                    <ChevronDown className="size-3.5 shrink-0" />
                </button>
            )}
            items={[
                { label: key('own'), icon: mark(chosen === null), onSelect: () => onChoose(null) },
                ...cartons.map((carton) => ({
                    label: (
                        <span className="flex flex-1 items-center justify-between gap-4">
                            {key('name', { number: number(carton.number) })}
                            <span className="text-xs text-muted">{isOverfilled(carton) ? key('over', { value: number(-carton.left) }) : carton.left > 0.0001 ? key('left_value', { value: number(carton.left) }) : ''}</span>
                        </span>
                    ),
                    icon: mark(chosen === carton.number),
                    onSelect: () => onChoose(carton.number),
                })),
                { label: '', divider: true },
                { label: key('new'), icon: <Plus className="size-3.5" />, onSelect: () => onChoose('new') },
            ]}
        />
    );
}

/**
 * The shared cartons of the invoice, a row each: its space, the packets it holds, what is in it, and the room left. It is one carton,
 * so packets over what it holds are shown in red with a button that adds the other carton they need. With none it is only a button.
 */
function SharedCartons({
    cartons,
    errors,
    onChange,
    onAdd,
    onRemove,
}: {
    cartons: FilledSharedCarton[];
    /** The message under a field of a carton, by the carton's key. */
    errors: (key: string, field: string) => string | undefined;
    onChange: (key: string, changes: Partial<SharedCartonState>) => void;
    /** Adds a carton, with the packing of the given one when its packets are too many. */
    onAdd: (like?: SharedCartonState) => void;
    onRemove: (key: string) => void;
}) {
    const t = useT();
    const key = (name: string, replace = {}) => t(`filament/resources/purchase_invoice.shared_cartons.${name}`, replace);
    const add = (
        <Button size="sm" icon={<Plus className="size-4" />} onClick={() => onAdd()}>
            {key('add')}
        </Button>
    );
    const info = <InfoButton title={key('title')} explanation={key('info.explanation')} example={key('info.example')} />;

    if (cartons.length === 0) {
        return (
            <div className="flex items-center gap-1">
                {add}
                {info}
            </div>
        );
    }

    const head = 'px-2 py-2 text-start font-medium whitespace-nowrap';
    const cell = 'px-2 py-2 align-middle whitespace-nowrap';

    return (
        <section className="overflow-hidden rounded-xl border border-line bg-surface">
            <div className="flex items-center justify-between gap-2 border-b border-line px-3.5 py-2">
                <p className="flex items-center gap-1.5 text-sm font-semibold">
                    <Archive className="size-4 text-accent" />
                    {key('title')}
                    {info}
                </p>
                {add}
            </div>
            <div className="overflow-x-auto">
                <table className="w-full text-sm [&>tbody+tbody]:border-t [&>tbody+tbody]:border-line">
                    <thead>
                        <tr className="border-b border-line bg-subtle/60 text-xs text-muted">
                            <th className={cn(head, 'ps-3.5')}>{key('carton')}</th>
                            <th className={head}>{key('cbm')}</th>
                            <th className={head}>{key('holds')}</th>
                            <th className={head}>{key('inside')}</th>
                            <th className={head}>{key('left')}</th>
                            <th className={cn(head, 'w-10 pe-3')} />
                        </tr>
                    </thead>
                    {cartons.map((carton) => {
                        const over = isOverfilled(carton);
                        const messages = [carton.lines === 0 ? errors(carton.key, 'number') : undefined, errors(carton.key, 'carton_cbm'), over ? undefined : errors(carton.key, 'boxes_per_carton')].filter(Boolean);
                        return (
                            <tbody key={carton.key} className={cn(over && 'bg-danger-soft/40')}>
                                <tr>
                                    <td className={cn(cell, 'ps-3.5 font-semibold')}>{key('name', { number: number(carton.number) })}</td>
                                    <td className={cell}>
                                        <div className="w-20 sm:w-24">
                                            <UnitInput value={carton.carton_cbm} invalid={Boolean(errors(carton.key, 'carton_cbm'))} onChange={(value) => onChange(carton.key, { carton_cbm: value })} />
                                        </div>
                                    </td>
                                    <td className={cell}>
                                        <div className="w-20 sm:w-24">
                                            <UnitInput value={carton.boxes_per_carton} invalid={over || Boolean(errors(carton.key, 'boxes_per_carton'))} onChange={(value) => onChange(carton.key, { boxes_per_carton: value })} />
                                        </div>
                                    </td>
                                    <td className={cn(cell, 'tabular-nums')}>{carton.lines === 0 ? <span className="text-faint">{key('empty')}</span> : key('inside_value', { packets: number(carton.packets), lines: number(carton.lines) })}</td>
                                    <td className={cell}>
                                        {toNumber(carton.boxes_per_carton) <= 0 ? (
                                            <span className="text-faint">—</span>
                                        ) : (
                                            <span title={carton.left > 0.0001 ? key('left_hint') : undefined}>
                                                <Badge tone={over ? 'danger' : carton.left > 0.0001 ? 'warning' : 'success'}>
                                                    {over ? key('over', { value: number(-carton.left) }) : carton.left > 0.0001 ? number(carton.left) : key('full')}
                                                </Badge>
                                            </span>
                                        )}
                                    </td>
                                    <td className={cn(cell, 'pe-3')}>
                                        <Button size="sm" variant="ghost" icon={<Trash2 className="size-4" />} onClick={() => onRemove(carton.key)} aria-label={t('admin.actions.remove')} />
                                    </td>
                                </tr>
                                {messages.length > 0 && (
                                    <tr>
                                        <td colSpan={6} className="px-3.5 pb-2.5 text-xs text-danger">
                                            {messages.map((message) => (
                                                <p key={message}>{message}</p>
                                            ))}
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        );
                    })}
                </table>
            </div>
            {cartons.filter(isOverfilled).map((carton) => (
                <div key={carton.key} className="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-danger/30 bg-danger-soft/40 px-3.5 py-2.5 text-[13px] text-danger" role="alert">
                    <span className="flex items-start gap-1.5 font-medium">
                        <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                        {overfilledMessage(t, carton)}
                    </span>
                    <Button size="sm" icon={<Plus className="size-4" />} onClick={() => onAdd(carton)}>
                        {key('add')}
                    </Button>
                </div>
            ))}
        </section>
    );
}

const overfilledMessage = (t: ReturnType<typeof useT>, carton: FilledSharedCarton) =>
    t('invoices.validation.shared_carton_overfilled', { number: number(carton.number), holds: number(toNumber(carton.boxes_per_carton)), packets: number(carton.packets), extra: number(-carton.left) });

/**
 * A line of an invoice entered by sets, as one row of its set's table: the item, its cost, its packing and its total, with no facts
 * around them. The row's colors are its set's; a row under no set chooses its set in the row.
 */
function SetLineRow({
    line,
    index,
    set,
    withPowers,
    errors,
    canRemove,
    scrollIntoView,
    sameItemLine,
    sharedCartons,
    onChooseCarton,
    onChange,
    onRemove,
    onSetKnown,
}: {
    line: LineState;
    index: number;
    /** The set the row is under, or null under "no set". */
    set: ColorSetOption | null;
    /** The invoice's lines take powers (not sunglasses): the row has its powers button. */
    withPowers: boolean;
    errors: Record<string, string>;
    canRemove: boolean;
    scrollIntoView: boolean;
    /** Another line of the invoice with this item, whose carton and cost a new row of the item starts with. */
    sameItemLine: (descriptionId: number) => LineState | undefined;
    sharedCartons: FilledSharedCarton[];
    onChooseCarton: (carton: number | 'new' | null) => void;
    onChange: (line: LineState) => void;
    onRemove: () => void;
    /** Tells the form which set the row's colors are, so the row shows under that set. */
    onSetKnown: (set: ColorSetOption | null) => void;
}) {
    const t = useT();
    const client = useQueryClient();
    const [groupsOpen, setGroupsOpen] = useState(false);
    const rowRef = useRef<HTMLTableRowElement>(null);
    const sharedCarton = sharedCartons.find((carton) => carton.number === line.shared_carton_number);
    const prefix = `items.${index}`;
    const error = (name: string) => errors[`${prefix}.${name}`];
    const field = (name: string) => t(`filament/resources/invoice_item.fields.${name}`);
    const packet = toNumber(line.pieces_per_packet);

    useEffect(() => {
        if (scrollIntoView) rowRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, [scrollIntoView]);

    const update = (changes: Partial<LineState>, sync = false) => {
        const next = { ...line, ...changes };
        onChange(sync ? syncQuantity(next) : next);
    };

    /**
     * Chooses the row's item. Under a set the row takes the set's colors and packet when the item's packet is the set's (an item
     * without a packet takes the set's); otherwise its colors are emptied and the row warns. A carton and cost not typed yet are
     * taken from another line of the same item.
     */
    const chooseItem = async (descriptionId: number | null, label: string | null) => {
        if (descriptionId === null) return update({ specific_description_id: null, description_label: null, item_packet: null });
        const facts = await client.fetchQuery(itemFactsQuery(descriptionId)).catch(() => null);
        const itemPacket = facts?.pieces_per_packet ?? null;
        const same = sameItemLine(descriptionId);
        const changes: Partial<LineState> = {
            specific_description_id: descriptionId,
            description_label: label,
            item_packet: itemPacket,
            ...(itemPacket !== null ? { pieces_per_packet: String(itemPacket) } : {}),
            ...(same && line.boxes_per_carton === '' ? { boxes_per_carton: same.boxes_per_carton } : {}),
            ...(same && line.carton_cbm === '' ? { carton_cbm: same.carton_cbm } : {}),
            ...(same && line.unit_cost === '' ? { unit_cost: same.unit_cost } : {}),
        };
        if (set) {
            const fits = itemPacket === null || itemPacket === setPieces(set);
            changes.planned_set = set;
            changes.pieces_per_packet = String(itemPacket ?? setPieces(set));
            changes.colors = fits ? colorsOfSet(line, set) : [];
        }
        update(changes, true);
    };

    // The row learns which set its colors are from the sets of its packet, the same list a row under no set picks from.
    const { data: setOptions } = useQuery({
        queryKey: ['options', '/purchase-invoices/color-set-options', '', { pieces: packet }],
        queryFn: () => api.get<{ data: ColorSetOption[] }>('/purchase-invoices/color-set-options', { pieces: packet, search: '' }),
        enabled: packet > 0,
        staleTime: 30_000,
    });
    const matchedSet = line.colors.length > 0 ? (setOptions?.data.find((option) => isMixOf(line.colors, option)) ?? null) : null;
    useEffect(() => {
        onSetKnown(matchedSet);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [matchedSet?.value]);

    const notes: { key: string; text: string; tone: 'warning' | 'danger' | 'muted' }[] = [];
    if (!set && line.colors.length > 0) notes.push({ key: 'colors', text: line.colors.map((color) => `${color.color_label ?? '—'} × ${number(toNumber(color.pieces))}`).join(' · '), tone: 'muted' });
    if (line.colors.length > 0 && setOptions && !matchedSet) notes.push({ key: 'free', text: t('filament/resources/purchase_invoice.color_entry.not_a_set'), tone: 'warning' });
    if (!set && setOptions && setOptions.data.length === 0) notes.push({ key: 'none', text: t('filament/resources/purchase_invoice.color_entry.no_sets', { pieces: number(packet) }), tone: 'warning' });
    if (set && line.specific_description_id !== null && line.colors.length === 0 && packet > 0 && packet !== setPieces(set)) {
        notes.push({ key: 'fit', text: t('filament/resources/purchase_invoice.color_entry.set_not_fit', { set: set.label, set_pieces: number(setPieces(set)), pieces: number(packet) }), tone: 'warning' });
    }
    lineMessages(errors, prefix).forEach((message, position) => notes.push({ key: `error${position}`, text: message, tone: 'danger' }));
    const groupsInvalid = Object.keys(errors).some((key) => key === `${prefix}.groups` || key.startsWith(`${prefix}.groups.`));
    const total = lineTotal(line);
    const cell = 'px-1.5 py-2 align-top';

    return (
        <tbody>
            <tr ref={rowRef} className={cn(notes.length > 0 && '[&>td]:pb-1')}>
                <td className={cn(cell, 'ps-3')}>
                    <div className="w-60">
                        <SearchSelect
                            endpoint="/purchase-invoices/line-options"
                            value={line.specific_description_id}
                            initialLabel={line.description_label}
                            placeholder={line.specific_description_id === null ? (line.description_label ?? undefined) : undefined}
                            invalid={Boolean(error('specific_description_id'))}
                            onChange={(value, option) => chooseItem(value === null ? null : Number(value), option?.label ?? null)}
                        />
                        {line.source_rows && <p className="mt-1 text-xs text-muted">{t('admin/purchases.excel.rows_label', { rows: line.source_rows })}</p>}
                    </div>
                </td>
                {!set && (
                    <td className={cell}>
                        <div className="w-48">
                            <SearchSelect
                                endpoint="/purchase-invoices/color-set-options"
                                query={{ pieces: packet }}
                                value={matchedSet?.value ?? null}
                                initialLabel={matchedSet?.label}
                                disabled={packet <= 0}
                                placeholder={t('filament/resources/purchase_invoice.actions.choose_color_set')}
                                onChange={(_, option) => update(option ? { colors: colorsOfSet(line, option as ColorSetOption), planned_set: option as ColorSetOption } : { colors: [] })}
                            />
                        </div>
                    </td>
                )}
                <td className={cn(cell, 'bg-accent-soft/50')}>
                    <div className="w-36">
                        <UnitInput money value={line.unit_cost} suffix="¥" invalid={Boolean(error('unit_cost') ?? error('price'))} onChange={(value) => update({ unit_cost: value })} />
                    </div>
                </td>
                <td className={cell}>
                    <div className="w-24">
                        <UnitInput value={line.boxes_count} invalid={Boolean(error('boxes_count'))} onChange={(value) => update({ boxes_count: value, entry_unit: 'packets' }, true)} />
                    </div>
                </td>
                <td className={cell}>
                    <div className="w-24">
                        <UnitInput value={line.sets} invalid={Boolean(error('sets'))} onChange={(value) => update({ sets: value, entry_unit: 'dozens', ...(toNumber(value) <= 0 ? { boxes_count: '' } : {}) }, true)} />
                    </div>
                </td>
                <td className={cell}>
                    <div className="w-20">
                        <UnitInput value={line.pieces_per_packet} disabled={set !== null || line.item_packet !== null} invalid={Boolean(error('pieces_per_packet'))} onChange={(value) => update({ pieces_per_packet: value }, true)} />
                    </div>
                </td>
                <td className={cell}>
                    <CartonPicker line={line} cartons={sharedCartons} onChoose={onChooseCarton} className="h-9.5 w-32" />
                </td>
                <td className={cell}>
                    <div className="w-20">
                        <UnitInput value={(sharedCarton ?? line).boxes_per_carton} disabled={sharedCarton !== undefined} invalid={Boolean(error('boxes_per_carton'))} onChange={(value) => update({ boxes_per_carton: value })} />
                    </div>
                </td>
                <td className={cell}>
                    <div className="w-24">
                        <UnitInput value={(sharedCarton ?? line).carton_cbm} disabled={sharedCarton !== undefined} invalid={Boolean(error('carton_cbm'))} onChange={(value) => update({ carton_cbm: value })} />
                    </div>
                </td>
                {withPowers && (
                    <td className={cell}>
                        <Button
                            size="sm"
                            className={cn('h-9', groupsInvalid && 'border-danger text-danger')}
                            icon={line.groups.length > 0 ? <Pencil className="size-4" /> : <Plus className="size-4" />}
                            onClick={() => setGroupsOpen(true)}
                        >
                            {line.groups.length > 0 ? t('filament/resources/purchase_invoice.color_entry.groups_count', { count: number(line.groups.length) }) : t('admin.actions.add')}
                        </Button>
                        {groupsOpen && (
                            <Modal
                                open
                                onClose={() => setGroupsOpen(false)}
                                title={field('groups')}
                                description={line.description_label ?? undefined}
                                footer={
                                    <Button variant="primary" onClick={() => setGroupsOpen(false)}>
                                        {t('admin.actions.close')}
                                    </Button>
                                }
                            >
                                <GroupsEditor line={line} error={error('groups')} onChange={(groups) => update({ groups })} />
                            </Modal>
                        )}
                    </td>
                )}
                <td className={cn(cell, 'pt-4 text-end font-semibold whitespace-nowrap tabular-nums')} dir="ltr">
                    {total > 0 ? yuan(total) : '—'}
                </td>
                <td className={cn(cell, 'pe-3')}>
                    {canRemove && (
                        <Button size="sm" variant="ghost" className="h-9" icon={<Trash2 className="size-4" />} onClick={onRemove} aria-label={t('admin.actions.remove')} />
                    )}
                </td>
            </tr>
            {notes.length > 0 && (
                <tr>
                    <td colSpan={10 + (set ? 0 : 1) + (withPowers ? 1 : 0)} className="px-3 pb-2.5 text-xs">
                        {notes.map((note) => (
                            <p key={note.key} className={note.tone === 'danger' ? 'text-danger' : note.tone === 'warning' ? 'text-warning' : 'text-muted'}>
                                {note.text}
                            </p>
                        ))}
                    </td>
                </tr>
            )}
        </tbody>
    );
}

/** The table of a set's rows, a body each: its header names what each row is typed in, the cost first so it is in sight. */
function SetTable({ withSetColumn, withPowers, children }: { withSetColumn: boolean; withPowers: boolean; children: ReactNode }) {
    const t = useT();
    const field = (name: string) => t(`filament/resources/invoice_item.fields.${name}`);
    const head = 'px-1.5 py-2 text-start font-medium whitespace-nowrap';

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm [&>tbody+tbody]:border-t [&>tbody+tbody]:border-line">
                <thead>
                    <tr className="border-b border-line bg-subtle/60 text-xs text-muted">
                        <th className={cn(head, 'ps-3')}>{t('filament/resources/purchase_invoice.fields.item')}</th>
                        {withSetColumn && <th className={head}>{t('filament/resources/purchase_invoice.color_entry.set')}</th>}
                        <th className={cn(head, 'bg-accent-soft/50 font-semibold text-accent')}>{t('filament/resources/purchase_invoice.fields.unit_cost')}</th>
                        <th className={head}>{field('boxes_count')}</th>
                        <th className={head}>{field('sets')}</th>
                        <th className={head}>{field('pieces_per_packet')}</th>
                        <th className={head}>{t('filament/resources/purchase_invoice.shared_cartons.carton')}</th>
                        <th className={head}>{field('boxes_per_carton')}</th>
                        <th className={head}>{field('carton_cbm')}</th>
                        {withPowers && <th className={head}>{t('filament/resources/purchase_invoice.color_entry.powers')}</th>}
                        <th className={cn(head, 'text-end')}>{t('filament/resources/purchase_invoice.fields.line_total')}</th>
                        <th className={cn(head, 'pe-3')} />
                    </tr>
                </thead>
                {children}
            </table>
        </div>
    );
}

function LineCard({
    line,
    index,
    values,
    errors,
    canViewCostPrice,
    canRemove,
    withPowers,
    scrollIntoView,
    sharedCartons,
    onChooseCarton,
    onChange,
    onRemove,
}: {
    line: LineState;
    index: number;
    values: FormValues;
    errors: Record<string, string>;
    canViewCostPrice: boolean;
    canRemove: boolean;
    /** The invoice's lines take powers (not sunglasses): the card has its packet groups. */
    withPowers: boolean;
    /** The line was just added: the page scrolls to it. */
    scrollIntoView: boolean;
    sharedCartons: FilledSharedCarton[];
    onChooseCarton: (carton: number | 'new' | null) => void;
    onChange: (line: LineState) => void;
    onRemove: () => void;
}) {
    const t = useT();
    const canCreate = useContext(InlineCreate);
    const client = useQueryClient();
    const fact = useFact();
    const leftFact = useLeftFact();
    /** Counts the sets picked, so the picker starts empty again after each one: a set fills the colors, it is not kept. */
    const [colorSetPicks, setColorSetPicks] = useState(0);
    const prefix = `items.${index}`;
    const error = (field: string) => errors[`${prefix}.${field}`];
    const field = (name: string) => t(`filament/resources/invoice_item.fields.${name}`);
    const dozens = line.entry_unit === 'dozens';

    const { data: item } = useQuery({ ...itemFactsQuery(line.specific_description_id ?? 0), enabled: line.specific_description_id !== null });

    const update = (changes: Partial<LineState>, sync = false) => {
        const next = { ...line, ...changes };
        onChange(sync ? syncQuantity(next) : next);
    };

    const cardRef = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (scrollIntoView) cardRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, [scrollIntoView]);

    /** Writes a ready set's colors in place of the line's. */
    const applyColorSet = (set: ColorSetOption) => {
        update({ colors: colorsOfSet(line, set) });
        setColorSetPicks((picks) => picks + 1);
    };

    /** Chooses the line's item, with its packet when the item has one. */
    const chooseItem = async (descriptionId: number | null, label: string | null) => {
        if (descriptionId === null) return update({ specific_description_id: null, description_label: null, item_packet: null });
        const facts = await client.fetchQuery(itemFactsQuery(descriptionId)).catch(() => null);
        const packet = facts?.pieces_per_packet ?? null;
        update({ specific_description_id: descriptionId, description_label: label, item_packet: packet, ...(packet !== null ? { pieces_per_packet: String(packet) } : {}) }, packet !== null);
    };

    // The facts under the fields, following the typing, as the panel's form shows them.
    const inSharedCarton = line.shared_carton_number != null;
    const cartons = cartonsOf(line, values);
    const cbm = lineCbm(line, values);
    const quantity = toNumber(line.boxes_count) * toNumber(line.pieces_per_packet);
    const cbmPrice = values.cbm_price;
    const transport = cbm * toNumber(cbmPrice);
    const cbmFacts: Fact[] =
        cbm > 0
            ? [
                  fact('line_cbm', cbm, 'info', <Package className="size-3" />, CBM_DECIMALS),
                  ...(cbmPrice !== ''
                      ? [
                            fact('transport_cost', transport, 'info', <Truck className="size-3" />),
                            fact('transport_cost_per_piece', quantity > 0 ? transport / quantity : null, 'info', <DollarSign className="size-3" />, 4),
                        ]
                      : []),
              ]
            : [];
    const rate = toNumber(values.exchange_rate);
    const total = lineTotal(line);
    const dozenCost = toNumber(line.unit_cost) * DOZEN;
    const costFacts: Fact[] = [fact('dozen_cost', dozenCost > 0 ? dozenCost : null, 'accent', <Grid2x2 className="size-3" />), fact('line_total', total > 0 ? total : null, 'accent', <Calculator className="size-3" />)];
    let finalUnitCost: number | null = null;
    if (rate > 0) {
        const transportPerPiece = quantity > 0 ? (cbm * toNumber(cbmPrice)) / quantity : 0;
        finalUnitCost = toNumber(line.unit_cost) > 0 ? toNumber(line.unit_cost) / rate + transportPerPiece : null;
        costFacts.push(fact('final_dozen_cost_usd', finalUnitCost === null ? null : finalUnitCost * DOZEN, 'accent', <CircleCheck className="size-3" />));
    }
    if (item && canViewCostPrice && item.cost_price !== null) {
        const previous = item.cost_price;
        const current = finalUnitCost === null ? 0 : finalUnitCost * DOZEN;
        const [tone, icon]: [Tone, ReactNode] =
            previous > 0 && current > previous + 0.0001
                ? ['danger', <ArrowUpRight key="up" className="size-3" />]
                : previous > 0 && current > 0 && current < previous - 0.0001
                  ? ['success', <ArrowDownRight key="down" className="size-3" />]
                  : ['gray', <Clock key="clock" className="size-3" />];
        costFacts.push(fact('previous_unit_cost', previous, tone, icon));
    }
    const colorPieces = line.colors.reduce((sum, color) => sum + toNumber(color.pieces), 0);
    const packet = toNumber(line.pieces_per_packet);
    const shownFields = /^(boxes_count|sets|pieces_per_packet|boxes_per_carton|carton_cbm|unit_cost|price|specific_description_id|colors|groups)(\.|$)/;
    const lineErrors = Object.entries(errors)
        .filter(([key]) => key.startsWith(`${prefix}.`) && !shownFields.test(key.slice(prefix.length + 1)))
        .map(([, message]) => message);

    return (
        <div ref={cardRef} className="rounded-xl border border-line bg-surface">
            <div className="flex items-center justify-between gap-2 border-b border-line px-4 py-2.5">
                <span className="text-[13px] font-semibold text-muted">
                    {t('filament/resources/purchase_invoice.fields.item')} {index + 1}
                    {line.source_rows && <span className="ms-2 text-xs font-normal">{t('admin/purchases.excel.rows_label', { rows: line.source_rows })}</span>}
                </span>
                {canRemove && (
                    <Button size="sm" variant="ghost" icon={<Trash2 className="size-4" />} onClick={onRemove} aria-label={t('admin.actions.remove')} className="text-danger hover:text-danger" />
                )}
            </div>
            <div className="space-y-5 p-4">
                <Field
                    label={t('filament/resources/purchase_invoice.fields.item')}
                    error={error('specific_description_id')}
                    required
                    hint={
                        item && (
                            <Facts
                                className="mt-0.5"
                                facts={[
                                    fact('available', item.available_quantity, item.available_quantity > 0 ? 'success' : 'danger', <Box className="size-3" />),
                                    fact('incoming', item.incoming_quantity, item.incoming_quantity > 0 ? 'info' : 'gray', <Truck className="size-3" />),
                                    fact('sale_price', item.sale_price, 'accent', <Tag className="size-3" />),
                                ]}
                            />
                        )
                    }
                >
                    {(id) => (
                        <SearchSelect
                            id={id}
                            endpoint="/purchase-invoices/line-options"
                            value={line.specific_description_id}
                            initialLabel={line.description_label}
                            placeholder={line.specific_description_id === null ? (line.description_label ?? undefined) : undefined}
                            invalid={Boolean(error('specific_description_id'))}
                            onChange={(value, option) => chooseItem(value === null ? null : Number(value), option?.label ?? null)}
                        />
                    )}
                </Field>

                <fieldset className="rounded-lg border border-line p-3.5">
                    <legend className="px-1.5 text-xs font-semibold text-muted">{t('filament/resources/purchase_invoice.sections.line_packing')}</legend>
                    <div className="mb-3 flex flex-wrap items-center gap-3">
                        <span className="text-[13px] font-medium">{field('entry_unit')}</span>
                        <div className="inline-flex rounded-lg bg-subtle p-1" role="radiogroup">
                            {(['packets', 'dozens'] as EntryUnit[]).map((unit) => (
                                <button
                                    key={unit}
                                    type="button"
                                    role="radio"
                                    aria-checked={line.entry_unit === unit}
                                    onClick={() => update({ entry_unit: unit }, true)}
                                    className={cn('rounded-md px-3 py-1 text-[13px] font-medium', line.entry_unit === unit ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}
                                >
                                    {field(unit === 'packets' ? 'boxes_count' : 'sets')}
                                </button>
                            ))}
                        </div>
                        <div className="flex items-center gap-3 sm:ms-auto">
                            <span className="text-[13px] font-medium">{t('filament/resources/purchase_invoice.shared_cartons.carton')}</span>
                            <CartonPicker line={line} cartons={sharedCartons} onChoose={onChooseCarton} />
                        </div>
                    </div>
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                        <Field label={field('boxes_count')} error={error('boxes_count')} required={!dozens}>
                            {(id) => <UnitInput id={id} value={line.boxes_count} disabled={dozens} invalid={Boolean(error('boxes_count'))} onChange={(value) => update({ boxes_count: value }, true)} />}
                        </Field>
                        <Field label={field('sets')} error={error('sets')} required={dozens}>
                            {(id) => <UnitInput id={id} value={line.sets} disabled={!dozens} invalid={Boolean(error('sets'))} onChange={(value) => update({ sets: value }, true)} />}
                        </Field>
                        <Field label={field('pieces_per_packet')} error={error('pieces_per_packet')} required>
                            {(id) => (
                                <UnitInput id={id} value={line.pieces_per_packet} disabled={line.item_packet !== null} invalid={Boolean(error('pieces_per_packet'))} onChange={(value) => update({ pieces_per_packet: value }, true)} />
                            )}
                        </Field>
                        {inSharedCarton ? (
                            cartons !== null && (
                                <div className="col-span-2 self-end">
                                    <Facts facts={[fact('shared_cartons', cartons, 'info', <Archive className="size-3" />), ...cbmFacts]} />
                                </div>
                            )
                        ) : (
                            <>
                                <Field
                                    label={field('boxes_per_carton')}
                                    error={error('boxes_per_carton')}
                                    required
                                    hint={cartons !== null && <Facts facts={[fact('cartons', cartons, 'info', <Archive className="size-3" />)]} />}
                                >
                                    {(id) => <UnitInput id={id} value={line.boxes_per_carton} invalid={Boolean(error('boxes_per_carton'))} onChange={(value) => update({ boxes_per_carton: value })} />}
                                </Field>
                                <Field label={field('carton_cbm')} error={error('carton_cbm')} required className="col-span-2 lg:col-span-1" hint={cbmFacts.length > 0 && <Facts facts={cbmFacts} />}>
                                    {(id) => <UnitInput id={id} value={line.carton_cbm} invalid={Boolean(error('carton_cbm'))} onChange={(value) => update({ carton_cbm: value })} />}
                                </Field>
                            </>
                        )}
                    </div>
                </fieldset>

                <fieldset className="space-y-4 rounded-lg border border-line p-3.5">
                    <legend className="px-1.5 text-xs font-semibold text-muted">{t('filament/resources/purchase_invoice.sections.line_specs')}</legend>
                    <div>
                        <div className="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                            <p className="text-[13px] font-medium">{field('colors')}</p>
                            <div className="w-full sm:w-72">
                                <SearchSelect
                                    key={colorSetPicks}
                                    endpoint="/purchase-invoices/color-set-options"
                                    query={{ pieces: packet }}
                                    value={null}
                                    disabled={packet <= 0}
                                    placeholder={t('filament/resources/purchase_invoice.actions.choose_color_set')}
                                    onChange={(_, option) => option && applyColorSet(option as ColorSetOption)}
                                />
                            </div>
                        </div>
                        {line.colors.length > 0 && (
                            <div className="mb-2 space-y-2">
                                {line.colors.map((color, colorIndex) => (
                                    <div key={color.key} className="flex items-start gap-2">
                                        <div className="min-w-0 flex-[3]">
                                            <SearchSelect
                                                endpoint="/options/colors"
                                                value={color.color_id}
                                                initialLabel={color.color_label}
                                                placeholder={color.color_id === null ? (color.color_label ?? undefined) : undefined}
                                                clearable={false}
                                                invalid={Boolean(error(`colors.${colorIndex}.color_id`))}
                                                onChange={(value, option) =>
                                                    update({ colors: line.colors.map((other) => (other.key === color.key ? { ...other, color_id: value === null ? null : Number(value), color_label: option?.label } : other)) })
                                                }
                                            />
                                            {error(`colors.${colorIndex}.color_id`) && <p className="mt-1 text-xs text-danger">{error(`colors.${colorIndex}.color_id`)}</p>}
                                        </div>
                                        <div className="min-w-0 flex-[2]">
                                            <UnitInput
                                                value={color.pieces}
                                                suffix={field('pieces')}
                                                invalid={Boolean(error(`colors.${colorIndex}.pieces`))}
                                                onChange={(value) => update({ colors: line.colors.map((other) => (other.key === color.key ? { ...other, pieces: value } : other)) })}
                                            />
                                        </div>
                                        <Button size="sm" variant="ghost" className="h-9.5" icon={<Trash2 className="size-4" />} aria-label={t('admin.actions.remove')} onClick={() => update({ colors: line.colors.filter((other) => other.key !== color.key) })} />
                                    </div>
                                ))}
                            </div>
                        )}
                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                size="sm"
                                icon={<Plus className="size-4" />}
                                disabled={packet > 0 && colorPieces >= packet - 0.0001}
                                onClick={() => update({ colors: [...line.colors, { key: newKey(), color_id: null, pieces: '' }] })}
                            >
                                {t('filament/resources/purchase_invoice.actions.add_color')}
                            </Button>
                            {canCreate.colors && (
                                <QuickCreate
                                    endpoint="/colors"
                                    title={t('admin/purchases.form.new_color')}
                                    label={t('filament/resources/color.fields.name')}
                                    onCreated={(option) => update({ colors: [...line.colors, { key: newKey(), color_id: option.value, color_label: option.label, pieces: '' }] })}
                                />
                            )}
                            <Facts facts={[leftFact(packet - colorPieces, 'colors', packet)]} />
                            {canCreate.color_sets && line.colors.length > 0 && Math.abs(packet - colorPieces) <= 0.0001 && line.colors.every((color) => color.color_id !== null) && (
                                <QuickCreate
                                    endpoint="/color-sets"
                                    title={t('filament/resources/purchase_invoice.actions.save_as_color_set')}
                                    label={t('filament/resources/color_set.fields.name')}
                                    body={{ colors: line.colors.map((color) => ({ color_id: color.color_id, pieces: toNumber(color.pieces) })) }}
                                    onCreated={() => toast.success(t('admin.actions.saved'))}
                                    trigger={(open) => (
                                        <Button size="sm" variant="ghost" icon={<BookmarkPlus className="size-4" />} onClick={open}>
                                            {t('filament/resources/purchase_invoice.actions.save_as_color_set')}
                                        </Button>
                                    )}
                                />
                            )}
                        </div>
                        {error('colors') && <p className="mt-1.5 text-xs text-danger">{error('colors')}</p>}
                    </div>

                    {withPowers && (
                        <div>
                            <p className="mb-1.5 text-[13px] font-medium">{field('groups')}</p>
                            <GroupsEditor line={line} error={error('groups')} onChange={(groups) => update({ groups })} />
                        </div>
                    )}
                </fieldset>

                <fieldset className="rounded-lg border border-line p-3.5">
                    <legend className="px-1.5 text-xs font-semibold text-muted">{t('filament/resources/purchase_invoice.sections.line_cost')}</legend>
                    <Field label={t('filament/resources/purchase_invoice.fields.unit_cost')} error={error('unit_cost') ?? error('price')} required hint={<Facts facts={costFacts} />} className="max-w-xl">
                        {(id) => <UnitInput id={id} money value={line.unit_cost} suffix="¥" invalid={Boolean(error('unit_cost') ?? error('price'))} onChange={(value) => update({ unit_cost: value })} />}
                    </Field>
                </fieldset>
                {lineErrors.length > 0 && <p className="text-xs text-danger">{lineErrors.join(' ')}</p>}
            </div>
        </div>
    );
}

/** A figure of the amounts section, written large in a colored badge. */
function Figure({ label, value, tone }: { label: string; value: string; tone: 'accent' | 'success' | 'danger' | 'info' }) {
    const tones = { accent: 'bg-accent-soft text-accent', success: 'bg-success-soft text-success', danger: 'bg-danger-soft text-danger', info: 'bg-info-soft text-info' };
    return (
        <div className="min-w-0">
            <p className="text-xs font-medium text-muted">{label}</p>
            <p className={cn('mt-1.5 inline-block rounded-lg px-2.5 py-1 text-base font-semibold whitespace-nowrap tabular-nums', tones[tone])}>{value}</p>
        </div>
    );
}

function toState(invoice: PurchaseInvoice): FormValues {
    return {
        supplier_id: invoice.supplier_id,
        supplier_label: invoice.supplier?.name ?? null,
        invoice_category_id: invoice.invoice_category_id,
        category_label: invoice.category?.name ?? null,
        date: invoice.date ?? '',
        exchange_rate: text(invoice.exchange_rate),
        exchange_rate_source: invoice.exchange_rate_source,
        exchange_rate_source_url: invoice.exchange_rate_source_url,
        dinar_rate: text(invoice.dinar_rate),
        cbm_price: text(invoice.cbm_price),
        initial_payment: '',
        images: invoice.images,
        notes: invoice.notes ?? '',
        shared_cartons: invoice.shared_cartons.map((carton) => ({ key: newKey(), number: carton.number, boxes_per_carton: text(carton.boxes_per_carton), carton_cbm: text(carton.carton_cbm) })),
        items: invoice.items.map((line) =>
            syncQuantity({
                key: newKey(),
                id: line.id,
                specific_description_id: line.specific_description_id,
                description_label: line.description,
                entry_unit: 'packets',
                boxes_count: text(line.boxes_count),
                sets: '',
                pieces_per_packet: text(line.pieces_per_packet),
                item_packet: line.item?.pieces_per_packet ?? null,
                boxes_per_carton: text(line.boxes_per_carton),
                carton_cbm: text(line.carton_cbm),
                shared_carton_number: line.shared_carton_number,
                unit_cost: text(line.unit_cost),
                colors: line.colors.map((color) => ({ key: newKey(), id: color.id, color_id: color.color_id, color_label: color.color, pieces: text(color.pieces) })),
                groups: line.groups.map((group) => ({ key: newKey(), id: group.id, lens_power_id: group.lens_power_id, lens_power_label: group.lens_power, boxes_count: text(group.boxes_count) })),
            }),
        ),
    };
}

/** What the form sends: the fields the API reads, without the labels it keeps for its selects. */
function toPayload(values: FormValues, creating: boolean) {
    const withPowers = takesPowers(values.category_label);
    return {
        supplier_id: values.supplier_id,
        invoice_category_id: values.invoice_category_id,
        date: values.date,
        exchange_rate: values.exchange_rate,
        dinar_rate: values.dinar_rate || String(DEFAULT_DINAR_RATE),
        cbm_price: values.cbm_price,
        notes: values.notes || null,
        images: values.images.map((image) => image.path),
        ...(creating ? { initial_payment: values.initial_payment || null } : {}),
        shared_cartons: values.shared_cartons.map((carton) => ({ number: carton.number, boxes_per_carton: carton.boxes_per_carton, carton_cbm: carton.carton_cbm })),
        items: values.items.map((line) => ({
            id: line.id,
            specific_description_id: line.specific_description_id,
            entry_unit: line.entry_unit,
            boxes_count: line.boxes_count,
            sets: line.sets,
            pieces_per_packet: line.pieces_per_packet,
            shared_carton_number: line.shared_carton_number ?? null,
            ...(line.shared_carton_number == null ? { boxes_per_carton: line.boxes_per_carton, carton_cbm: line.carton_cbm } : {}),
            unit_cost: line.unit_cost,
            colors: line.colors.map((color) => ({ id: color.id, color_id: color.color_id, pieces: color.pieces })),
            groups: withPowers ? line.groups.map((group) => ({ id: group.id, lens_power_id: group.lens_power_id, boxes_count: group.boxes_count })) : [],
        })),
    };
}

function InvoiceForm({ initial, invoiceId, canChangeRate, canViewCostPrice, canCreate, cbmLocked, paidAmount, draftKey, bankAnswered, yuanBox }: {
    initial: FormValues;
    canCreate: InlineCreateAbilities;
    invoiceId?: number;
    canChangeRate: boolean;
    canViewCostPrice: boolean;
    cbmLocked: boolean;
    paidAmount: number;
    draftKey?: string;
    bankAnswered?: boolean;
    /** The yuan in the yuan box, which the initial payment of a new invoice comes out of. */
    yuanBox?: number;
}) {
    const t = useT();
    const navigate = useNavigate();
    const another = useCreateAnother();
    const creating = invoiceId === undefined;
    const form = useForm<FormValues>(initial);
    const { values, errors } = form;
    const [restored, setRestored] = useState(false);
    const [discarding, setDiscarding] = useState(false);
    const [enteringByHand, setEnteringByHand] = useState(false);
    const draftLoaded = useRef(false);
    const fact = useFact();
    const field = (name: string) => t(`filament/resources/invoice.fields.${name}`);

    // The copy of the form this browser keeps while a new invoice is typed, brought back when the page opens again (never the images).
    useEffect(() => {
        if (!draftKey || draftLoaded.current) return;
        draftLoaded.current = true;
        try {
            const saved = window.localStorage.getItem(draftKey);
            if (!saved) return;
            const draft = JSON.parse(saved) as Partial<FormValues>;
            form.setValues((current) => ({ ...current, ...draft, images: [], exchange_rate: canChangeRate ? (draft.exchange_rate ?? current.exchange_rate) : current.exchange_rate, exchange_rate_source: current.exchange_rate_source }));
            setRestored(true);
            toast.info(t('filament/resources/purchase_invoice.notifications.draft_restored.title'), t('filament/resources/purchase_invoice.notifications.draft_restored.body'));
        } catch {
            // A copy that cannot be read is ignored.
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [draftKey]);

    useEffect(() => {
        if (!draftKey) return;
        const timer = setTimeout(() => {
            try {
                // Only what the user changed is kept: an untouched form leaves no draft to bring back.
                if (JSON.stringify({ ...values, images: [] }) === JSON.stringify({ ...initial, images: [] })) window.localStorage.removeItem(draftKey);
                else window.localStorage.setItem(draftKey, JSON.stringify({ ...values, images: [] }));
            } catch {
                // Storage may be unavailable; the draft is only a convenience.
            }
        }, 600);
        return () => clearTimeout(timer);
    }, [draftKey, values, initial]);

    const forgetDraft = () => {
        try {
            if (draftKey) window.localStorage.removeItem(draftKey);
        } catch {
            // Nothing to forget.
        }
    };

    const { data: supplierDebt } = useQuery({
        queryKey: ['purchases', 'supplier-debt', values.supplier_id],
        queryFn: () => api.get<{ debt: number }>(`/purchase-invoices/supplier-debt/${values.supplier_id}`).then((response) => response.debt),
        enabled: creating && values.supplier_id !== null,
    });

    const save = useSave((body: ReturnType<typeof toPayload>) => (creating ? api.post<{ data: { id: number } }>('/purchase-invoices', body) : api.put<{ data: { id: number } }>(`/purchase-invoices/${invoiceId}`, body)), {
        invalidate: ['list', 'record', 'metric', 'purchases'],
        success: t('admin.actions.saved'),
        onSuccess: (result) => {
            forgetDraft();
            another.after(() => navigate(`/purchase-invoices/${result.data.id}`));
        },
        onError: form.fail,
    });

    const setLine = (index: number, line: LineState) => form.set('items', values.items.map((other, position) => (position === index ? line : other)));

    const sharedCartons = filledSharedCartons(values);
    /** Adds an empty shared carton with the first free number, and gives the number. */
    const addSharedCarton = (packing?: { boxes_per_carton: string; carton_cbm: string }) => {
        const free = freeCartonNumber(values.shared_cartons);
        form.set('shared_cartons', [...values.shared_cartons, { key: newKey(), number: free, boxes_per_carton: packing?.boxes_per_carton ?? '', carton_cbm: packing?.carton_cbm ?? '' }]);
        return free;
    };
    /** Puts a line in a shared carton, in a new one that starts with the packing typed on the line, or back in its own cartons. */
    const chooseCarton = (index: number, carton: number | 'new' | null) => setLine(index, { ...values.items[index], shared_carton_number: carton === 'new' ? addSharedCarton(values.items[index]) : carton });
    /** Removes a shared carton: its lines go in their own cartons of the same packing. */
    const removeSharedCarton = (key: string) => {
        const removed = values.shared_cartons.find((carton) => carton.key === key);
        if (!removed) return;
        form.set('shared_cartons', values.shared_cartons.filter((carton) => carton.key !== key));
        form.set(
            'items',
            values.items.map((line) => (line.shared_carton_number === removed.number ? { ...line, shared_carton_number: null, boxes_per_carton: removed.boxes_per_carton, carton_cbm: removed.carton_cbm } : line)),
        );
    };

    const [colorEntry, setColorEntry] = useState<ColorEntry>(rememberedColorEntry);
    /** By sets, "add a set" was pressed: a box waits for the set to be chosen. */
    const [addingSet, setAddingSet] = useState(false);
    /** The line just added, which the page scrolls to. */
    const [scrollToKey, setScrollToKey] = useState<string | null>(null);
    /** By sets, the set each line's colors are, by the line's key, as the lines report them. */
    const [lineSets, setLineSets] = useState<Record<string, ColorSetOption | null>>({});
    const knowLineSet = (key: string, set: ColorSetOption | null) =>
        setLineSets((known) => (key in known && (known[key]?.value ?? null) === (set?.value ?? null) ? known : { ...known, [key]: set }));
    /** A new line for a set, right after the last line under it, or at the end. Under a set it starts with the set's packet. */
    const addLineFor = (set: ColorSetOption | null, after?: number) => {
        const line = { ...emptyLine(), planned_set: set, pieces_per_packet: set ? String(setPieces(set)) : '' };
        form.set('items', after === undefined ? [...values.items, line] : [...values.items.slice(0, after + 1), line, ...values.items.slice(after + 1)]);
        setScrollToKey(line.key);
    };
    const chooseColorEntry = (entry: ColorEntry) => {
        setColorEntry(entry);
        try {
            window.localStorage.setItem(COLOR_ENTRY_KEY, entry);
        } catch {
            // Remembering the choice is only a convenience.
        }
    };

    /** A new invoice asks first how its lines are entered, until one is chosen, something is typed, or the server reports a line. */
    const choosingEntry = creating && !enteringByHand && values.shared_cartons.length === 0 && values.items.every(isEmptyLine) && !Object.keys(errors).some((key) => key.startsWith('items.'));

    /** A sunglasses invoice has no powers: the lines hide them and the form sends none. */
    const withPowers = takesPowers(values.category_label);

    const lineCard = (line: LineState, index: number) => (
        <LineCard
            key={line.key}
            line={line}
            index={index}
            values={values}
            errors={errors}
            canViewCostPrice={canViewCostPrice}
            canRemove={values.items.length > 1}
            withPowers={withPowers}
            scrollIntoView={line.key === scrollToKey}
            sharedCartons={sharedCartons}
            onChooseCarton={(carton) => chooseCarton(index, carton)}
            onChange={(next) => setLine(index, next)}
            onRemove={() => form.set('items', values.items.filter((_, position) => position !== index))}
        />
    );

    const setRow = (line: LineState, index: number, set: ColorSetOption | null) => (
        <SetLineRow
            key={line.key}
            line={line}
            index={index}
            set={set}
            withPowers={withPowers}
            errors={errors}
            canRemove
            scrollIntoView={line.key === scrollToKey}
            sameItemLine={(descriptionId) => values.items.find((other) => other.key !== line.key && other.specific_description_id === descriptionId)}
            sharedCartons={sharedCartons}
            onChooseCarton={(carton) => chooseCarton(index, carton)}
            onChange={(next) => setLine(index, next)}
            onRemove={() => {
                const rest = values.items.filter((_, position) => position !== index);
                form.set('items', rest.length > 0 ? rest : [emptyLine()]);
            }}
            onSetKnown={(known) => knowLineSet(line.key, known)}
        />
    );

    /**
     * By sets, the lines under their sets, in the order each set first shows; a line without a set yet goes under the one it was added
     * for. A line nothing was typed in and no set was started for (the one a new invoice starts with) is not shown, and is not sent.
     */
    const setGroups: { set: ColorSetOption | null; lines: { line: LineState; index: number }[] }[] = [];
    values.items.forEach((line, index) => {
        if (isUntouched(line)) return;
        const set = lineSets[line.key] ?? line.planned_set ?? null;
        let group = setGroups.find((other) => (other.set?.value ?? null) === (set?.value ?? null));
        if (!group) {
            group = { set, lines: [] };
            setGroups.push(group);
        }
        group.lines.push({ line, index });
    });

    /**
     * Starts a set: an empty line nothing was chosen in takes it, else a line for it goes after its last line, or at the end when the
     * invoice has none of it yet. The page scrolls to that line.
     */
    const startSet = (set: ColorSetOption) => {
        setAddingSet(false);
        const empty = values.items.findIndex((line) => isEmptyLine(line) && !line.planned_set);
        if (empty !== -1) {
            setLine(empty, { ...values.items[empty], planned_set: set, pieces_per_packet: String(setPieces(set)) });
            setScrollToKey(values.items[empty].key);
            return;
        }
        const group = setGroups.find((other) => other.set?.value === set.value);
        addLineFor(set, group ? group.lines[group.lines.length - 1].index : undefined);
    };

    /**
     * The lines of a reviewed Excel file go after the lines already typed, in place of an empty one the form starts with. Its shared
     * cartons come with them, each with its number, or the first free one when the form already has a carton of that number.
     */
    const fillFromExcel = (imported: ImportedLine[], importedCartons: ImportedCarton[]) => {
        const cartons = [...values.shared_cartons];
        const numbers = new Map<number, number>();
        for (const carton of importedCartons) {
            const taken = cartons.some((other) => other.number === carton.number);
            const given = taken ? freeCartonNumber([...cartons, ...importedCartons]) : carton.number;
            numbers.set(carton.number, given);
            cartons.push({ key: newKey(), number: given, boxes_per_carton: text(carton.boxes_per_carton), carton_cbm: text(carton.carton_cbm) });
        }
        const lines = imported.map((line) =>
            syncQuantity({
                ...emptyLine(),
                source_rows: line.source_rows,
                specific_description_id: line.specific_description_id,
                description_label: line.description_label,
                boxes_count: text(line.boxes_count),
                pieces_per_packet: text(line.pieces_per_packet),
                boxes_per_carton: text(line.boxes_per_carton),
                shared_carton_number: line.shared_carton_number === null ? null : (numbers.get(line.shared_carton_number) ?? null),
                carton_cbm: text(line.carton_cbm),
                unit_cost: text(line.unit_cost),
                colors: line.colors.map((color) => ({ key: newKey(), color_id: color.color_id, color_label: color.color_label, pieces: text(color.pieces) })),
                groups: line.groups.map((group) => ({
                    key: newKey(),
                    lens_power_id: group.lens_power_id,
                    lens_power_label: group.lens_power_label,
                    unmatched_power: group.lens_power_id === null,
                    boxes_count: text(group.packets),
                })),
            }),
        );
        form.set('shared_cartons', cartons);
        form.set('items', [...values.items.filter((line) => !isEmptyLine(line)), ...lines]);
        toast.success(t('admin/purchases.excel.filled', { count: lines.length }));
    };
    const total = values.items.reduce((sum, line) => sum + lineTotal(line), 0);
    const totalCbm = values.items.reduce((sum, line) => sum + lineCbm(line, values), 0);
    const rate = toNumber(values.exchange_rate);
    const perDollar = dinarsPerDollar(values.dinar_rate);
    const remaining = total - paidAmount;
    const dinarRate = toNumber(values.dinar_rate);
    const dinarRateOk = dinarRate >= MIN_DINAR_RATE && dinarRate <= MAX_DINAR_RATE;
    const initialPayment = toNumber(values.initial_payment);
    const afterPayment = total - initialPayment;
    const generalErrors = errorsUnder(errors, 'items').filter((message) => errors.items === message);

    const sourceHint = values.exchange_rate_source && (
        <span>
            {t('filament/resources/purchase_invoice.exchange_rate_source_hint', { source: '\u0000' }).split('\u0000')[0]}
            {values.exchange_rate_source_url ? (
                <a href={values.exchange_rate_source_url} target="_blank" rel="noopener noreferrer" className="text-accent underline">
                    {values.exchange_rate_source.label} ↗
                </a>
            ) : (
                values.exchange_rate_source.label
            )}
            {t('filament/resources/purchase_invoice.exchange_rate_source_hint', { source: '\u0000' }).split('\u0000')[1]}
        </span>
    );

    return (
        <InlineCreate.Provider value={canCreate}>
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    const unresolvedLine = withPowers ? values.items.find((line) => line.groups.some((group) => group.unmatched_power)) : undefined;
                    if (unresolvedLine) {
                        toast.error(t('admin/purchases.excel.unmatched_powers', { rows: unresolvedLine.source_rows ?? '' }));
                        return;
                    }
                    const overfilled = sharedCartons.find(isOverfilled);
                    if (overfilled) {
                        toast.error(overfilledMessage(t, overfilled));
                        return;
                    }
                    if (colorEntry === 'sets') {
                        const sending = values.items.filter((line) => !isUntouched(line));
                        if (sending.length === 0) {
                            toast.error(t('filament/resources/purchase_invoice.color_entry.add_set_first'));
                            return;
                        }
                        if (sending.length !== values.items.length) form.set('items', sending);
                        save.mutate(toPayload({ ...values, items: sending }, creating));
                        return;
                    }
                    save.mutate(toPayload(values, creating));
                }}
                className="space-y-5"
            >
                {creating && !bankAnswered && (
                    <div className="flex items-start gap-3 rounded-xl border border-warning/40 bg-warning-soft p-3.5 text-sm">
                        <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" />
                        <div>
                            <p className="font-medium">{t('filament/resources/purchase_invoice.notifications.exchange_rate_unavailable.title')}</p>
                            <p className="text-muted">{t('filament/resources/purchase_invoice.notifications.exchange_rate_unavailable.body')}</p>
                        </div>
                    </div>
                )}
                {restored && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-info/30 bg-info-soft p-3.5 text-sm">
                        <span className="flex items-center gap-2">
                            <Info className="size-4 text-info" />
                            {t('filament/resources/purchase_invoice.notifications.draft_restored.title')}
                        </span>
                        <Button size="sm" icon={<Trash2 className="size-4" />} onClick={() => setDiscarding(true)}>
                            {t('filament/resources/purchase_invoice.actions.discard_draft.label')}
                        </Button>
                    </div>
                )}

                <Card>
                    <CardHeader title={t('filament/resources/purchase_invoice.sections.details')} icon={<FileText className="size-4.5" />} />
                    <CardBody className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        <Field label={field('supplier_id')} error={errors.supplier_id} required>
                            {(id) => (
                                <SearchSelect
                                    id={id}
                                    endpoint="/options/suppliers"
                                    value={values.supplier_id}
                                    initialLabel={values.supplier_label}
                                    invalid={Boolean(errors.supplier_id)}
                                    onChange={(value, option) => {
                                        form.set('supplier_id', value === null ? null : Number(value));
                                        form.set('supplier_label', option?.label ?? null);
                                    }}
                                />
                            )}
                        </Field>
                        <Field label={field('invoice_category_id')} error={errors.invoice_category_id} required>
                            {(id) => (
                                <div className="flex gap-1.5">
                                    <div className="min-w-0 flex-1">
                                        <SearchSelect
                                            id={id}
                                            endpoint="/options/invoice-categories"
                                            value={values.invoice_category_id}
                                            initialLabel={values.category_label}
                                            invalid={Boolean(errors.invoice_category_id)}
                                            onChange={(value, option) => {
                                                form.set('invoice_category_id', value === null ? null : Number(value));
                                                form.set('category_label', option?.label ?? null);
                                            }}
                                        />
                                    </div>
                                    {canCreate.invoice_categories && (
                                        <QuickCreate
                                            endpoint="/invoice-categories"
                                            title={t('admin/purchases.form.new_category')}
                                            label={t('filament/resources/category.fields.name')}
                                            onCreated={(option) => {
                                                form.set('invoice_category_id', option.value);
                                                form.set('category_label', option.label);
                                            }}
                                        />
                                    )}
                                </div>
                            )}
                        </Field>
                        <Field label={field('date')} error={errors.date} required>
                            {(id) => <DateInput id={id} value={values.date} onChange={(picked) => form.set('date', picked)} invalid={Boolean(errors.date)} />}
                        </Field>
                        <Field label={field('exchange_rate')} error={errors.exchange_rate} required={canChangeRate} hint={sourceHint}>
                            {(id) => (
                                <UnitInput
                                    id={id}
                                    prefix="1 $ ="
                                    suffix="¥"
                                    value={values.exchange_rate}
                                    disabled={!canChangeRate}
                                    invalid={Boolean(errors.exchange_rate)}
                                    onChange={(value) => {
                                        form.set('exchange_rate', value);
                                        form.set('exchange_rate_source', { value: 'manual', label: t('filament/resources/invoice.exchange_rate_sources.manual'), color: null });
                                        form.set('exchange_rate_source_url', null);
                                    }}
                                />
                            )}
                        </Field>
                        {SHOW_DINARS && (
                            <Field
                                label={field('dinar_rate')}
                                error={errors.dinar_rate}
                                required
                                hint={
                                    dinarRate <= 0 ? (
                                        t('filament/resources/purchase_invoice.dinar_rate.how_to_type')
                                    ) : (
                                        <span className="flex flex-wrap items-center gap-1.5">
                                            <Badge tone={dinarRateOk ? 'success' : 'danger'} icon={dinarRateOk ? <CircleCheck className="size-3" /> : <TriangleAlert className="size-3" />}>
                                                {t('filament/resources/purchase_invoice.dinar_rate.per_dollar', { value: number(perDollar) })}
                                            </Badge>
                                            <span className={dinarRateOk ? '' : 'text-danger'}>
                                                {dinarRateOk ? t('filament/resources/purchase_invoice.dinar_rate.per_hundred', { value: number(dinarRate * 1000) }) : t('filament/resources/purchase_invoice.dinar_rate.out_of_range')}
                                            </span>
                                        </span>
                                    )
                                }
                            >
                                {(id) => <UnitInput id={id} prefix="100 $ =" suffix={t('filament/resources/purchase_invoice.dinar_rate_unit')} value={values.dinar_rate} invalid={Boolean(errors.dinar_rate)} onChange={(value) => form.set('dinar_rate', value)} />}
                            </Field>
                        )}
                        <Field
                            label={field('cbm_price')}
                            error={errors.cbm_price}
                            required={!cbmLocked}
                            hint={cbmLocked ? t('filament/resources/purchase_invoice.cbm_price_locked_hint') : t('filament/resources/purchase_invoice.cbm_price_hint')}
                        >
                            {(id) => <UnitInput id={id} money suffix="$" value={values.cbm_price} disabled={cbmLocked} invalid={Boolean(errors.cbm_price)} onChange={(value) => form.set('cbm_price', value)} />}
                        </Field>
                    </CardBody>
                </Card>

                <div className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-[15px] font-semibold">{t('filament/resources/purchase_invoice.fields.items')}</h2>
                        {!choosingEntry && (
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="text-[13px] font-medium">{t('filament/resources/purchase_invoice.color_entry.label')}</span>
                                <div className="inline-flex rounded-lg bg-subtle p-1" role="radiogroup" aria-label={t('filament/resources/purchase_invoice.color_entry.label')}>
                                    {(['free', 'sets'] as ColorEntry[]).map((entry) => (
                                        <button
                                            key={entry}
                                            type="button"
                                            role="radio"
                                            aria-checked={colorEntry === entry}
                                            onClick={() => chooseColorEntry(entry)}
                                            className={cn('rounded-md px-3 py-1 text-[13px] font-medium', colorEntry === entry ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}
                                        >
                                            {t(`filament/resources/purchase_invoice.color_entry.${entry}`)}
                                        </button>
                                    ))}
                                </div>
                                {creating && <ExcelImport onFill={fillFromExcel} />}
                            </div>
                        )}
                    </div>
                    {choosingEntry && <EntryChoice onFill={fillFromExcel} onManual={() => setEnteringByHand(true)} />}
                    {!choosingEntry && (
                        <SharedCartons
                            cartons={sharedCartons}
                            errors={(key, name) => errors[`shared_cartons.${values.shared_cartons.findIndex((carton) => carton.key === key)}.${name}`]}
                            onChange={(key, changes) => form.set('shared_cartons', values.shared_cartons.map((carton) => (carton.key === key ? { ...carton, ...changes } : carton)))}
                            onAdd={addSharedCarton}
                            onRemove={removeSharedCarton}
                        />
                    )}
                    {!choosingEntry &&
                        (colorEntry === 'sets'
                            ? setGroups.map((group) => (
                                  <section key={group.set?.value ?? 'none'} className="overflow-hidden rounded-xl border border-accent/40 bg-surface">
                                      <div className="border-b border-accent/30 bg-accent-soft px-3.5 py-2.5">
                                          <p className="flex flex-wrap items-center gap-1.5 text-sm font-semibold">
                                              <Palette className="size-4 text-accent" />
                                              {group.set ? group.set.label : t('filament/resources/purchase_invoice.color_entry.no_set')}
                                              <span className="font-normal text-muted">· {t('filament/resources/purchase_invoice.color_entry.lines_count', { count: number(group.lines.length) })}</span>
                                          </p>
                                          {group.set && (
                                              <p className="text-xs text-muted">
                                                  {t('filament/resources/purchase_invoice.color_entry.current_set_packet', {
                                                      pieces: number(setPieces(group.set)),
                                                      colors: group.set.colors.map((color) => `${color.color} × ${number(color.pieces)}`).join(' · '),
                                                  })}
                                              </p>
                                          )}
                                      </div>
                                      <SetTable withSetColumn={!group.set} withPowers={withPowers}>
                                          {group.lines.map(({ line, index }) => setRow(line, index, group.set))}
                                      </SetTable>
                                      {group.set && (
                                          <div className="border-t border-line px-3 py-2.5">
                                              <Button size="sm" icon={<Plus className="size-4" />} onClick={() => addLineFor(group.set, group.lines[group.lines.length - 1].index)}>
                                                  {t('filament/resources/purchase_invoice.color_entry.add_to_set')}
                                              </Button>
                                          </div>
                                      )}
                                  </section>
                              ))
                            : values.items.map((line, index) => lineCard(line, index)))}
                    {generalErrors.length > 0 && <p className="text-sm text-danger">{generalErrors.join(' ')}</p>}
                    {!choosingEntry && colorEntry === 'sets' && addingSet && (
                        <section className="rounded-xl border border-dashed border-accent/50 bg-surface p-3.5">
                            <div className="mb-2 flex items-center justify-between gap-2">
                                <p className="flex items-center gap-1.5 text-sm font-semibold">
                                    <Palette className="size-4 text-accent" />
                                    {t('filament/resources/purchase_invoice.color_entry.new_set')}
                                </p>
                                <Button size="sm" variant="ghost" icon={<X className="size-4" />} aria-label={t('admin.actions.cancel')} onClick={() => setAddingSet(false)} />
                            </div>
                            <div className="max-w-xl">
                                <SearchSelect
                                    endpoint="/purchase-invoices/color-set-options"
                                    value={null}
                                    defaultOpen
                                    placeholder={t('filament/resources/purchase_invoice.actions.choose_color_set')}
                                    onChange={(_, option) => option && startSet(option as ColorSetOption)}
                                />
                                <p className="mt-1.5 text-xs text-muted">{t('filament/resources/purchase_invoice.color_entry.new_set_hint')}</p>
                            </div>
                        </section>
                    )}
                    {!choosingEntry &&
                        (colorEntry === 'sets' ? (
                            !addingSet && (
                                <Button icon={<Plus className="size-4" />} onClick={() => setAddingSet(true)}>
                                    {t('filament/resources/purchase_invoice.color_entry.new_set')}
                                </Button>
                            )
                        ) : (
                            <Button icon={<Plus className="size-4" />} onClick={() => addLineFor(null)}>
                                {t('filament/resources/purchase_invoice.actions.add_line')}
                            </Button>
                        ))}
                </div>

                <Card>
                    <CardHeader title={t('filament/resources/purchase_invoice.sections.amounts')} icon={<Banknote className="size-4.5" />} />
                    <CardBody className={cn('grid grid-cols-2 gap-4 md:grid-cols-3', SHOW_DINARS ? 'xl:grid-cols-6' : 'xl:grid-cols-5')}>
                        <Figure label={field('amount')} value={yuan(total)} tone="accent" />
                        <Figure label={field('amount_usd')} value={rate > 0 ? dollars(total / rate) : '—'} tone="accent" />
                        {SHOW_DINARS && <Figure label={field('amount_iqd')} value={rate > 0 && perDollar !== null ? dinars((total / rate) * perDollar) : '—'} tone="accent" />}
                        <Figure label={field('paid_amount')} value={yuan(paidAmount)} tone="success" />
                        <Figure label={field('remaining')} value={yuan(remaining)} tone={remaining > 0 ? 'danger' : 'success'} />
                        <Figure label={field('cbm')} value={number(totalCbm, CBM_DECIMALS)} tone="info" />
                    </CardBody>
                </Card>

                {creating && (
                    <Card>
                        <CardBody className="space-y-3">
                            <Field label={t('filament/resources/purchase_invoice.fields.initial_payment')} error={errors.initial_payment} className="max-w-xl">
                                {(id) => <UnitInput id={id} money suffix="¥" value={values.initial_payment} invalid={Boolean(errors.initial_payment)} onChange={(value) => form.set('initial_payment', value)} />}
                            </Field>
                            <Facts
                                facts={[
                                    ...(yuanBox !== undefined ? [fact('yuan_box', yuanBox, initialPayment > yuanBox + 0.004 ? 'danger' : 'info', <Banknote className="size-3" />)] : []),
                                    ...(supplierDebt !== undefined ? [fact('supplier_debt', supplierDebt, supplierDebt > 0 ? 'danger' : 'success', <Store className="size-3" />)] : []),
                                    fact('invoice_amount', total, 'info', <Receipt className="size-3" />),
                                    fact('remaining_after_payment', afterPayment, afterPayment < 0 ? 'danger' : afterPayment > 0 ? 'warning' : 'success', <Receipt className="size-3" />),
                                    ...(supplierDebt !== undefined
                                        ? [fact('supplier_debt_after', supplierDebt + Math.max(afterPayment, 0), supplierDebt + Math.max(afterPayment, 0) > 0 ? 'danger' : 'success', <Scale className="size-3" />)]
                                        : []),
                                ]}
                            />
                            <div className="flex items-start gap-3 rounded-lg bg-info-soft p-3 text-sm">
                                <Info className="mt-0.5 size-4 shrink-0 text-info" />
                                <div>
                                    <p className="font-medium">{t('filament/resources/purchase_invoice.initial_payment_note.heading')}</p>
                                    <p className="text-muted">{t('filament/resources/purchase_invoice.initial_payment_note.description')}</p>
                                </div>
                            </div>
                        </CardBody>
                    </Card>
                )}

                <Card>
                    <CardBody className="grid gap-5 md:grid-cols-2">
                        <Field label={field('images')} error={errorsUnder(errors, 'images')[0]}>
                            {() => <FileField endpoint="/purchase-invoices/uploads" extra={{ kind: 'images' }} accept="image/jpeg,image/png,image/webp" multiple images files={values.images} onChange={(files) => form.set('images', files)} />}
                        </Field>
                        <Field label={field('notes')} error={errors.notes}>
                            {(id) => <Textarea id={id} rows={4} value={values.notes} onChange={(event) => form.set('notes', event.target.value)} />}
                        </Field>
                    </CardBody>
                </Card>

                <div className="sticky bottom-0 z-10 -mx-4 flex justify-end gap-2 border-t border-line bg-canvas/90 px-4 py-3 backdrop-blur sm:mx-0 sm:rounded-xl sm:border">
                    <Button onClick={() => navigate(invoiceId ? `/purchase-invoices/${invoiceId}` : '/purchase-invoices')}>{t('admin.actions.cancel')}</Button>
                    {creating && <CreateAnotherButton another={another} disabled={save.isPending} />}
                    <Button type="submit" variant="primary" loading={save.isPending} onClick={() => another.ask(false)}>
                        {creating ? t('admin.actions.create') : t('admin.actions.save_changes')}
                    </Button>
                </div>

                <ConfirmDialog
                    open={discarding}
                    onClose={() => setDiscarding(false)}
                    onConfirm={() => {
                        forgetDraft();
                        setDiscarding(false);
                        setRestored(false);
                        form.setValues(initial);
                    }}
                    title={t('filament/resources/purchase_invoice.actions.discard_draft.heading')}
                    description={t('filament/resources/purchase_invoice.actions.discard_draft.description')}
                    confirmLabel={t('filament/resources/purchase_invoice.actions.discard_draft.submit')}
                />
            </form>
        </InlineCreate.Provider>
    );
}

export function CreatePurchaseInvoicePage() {
    const t = useT();
    const { data: session } = useSession();
    const { data, error, isLoading } = useQuery({ queryKey: ['purchases', 'create-defaults'], queryFn: () => api.get<CreateDefaults>('/purchase-invoices/create'), staleTime: 0, gcTime: 0 });
    const initial = useMemo<FormValues | null>(
        () =>
            data
                ? {
                      supplier_id: null,
                      supplier_label: null,
                      invoice_category_id: null,
                      category_label: null,
                      date: data.date,
                      exchange_rate: text(data.exchange_rate),
                      exchange_rate_source: data.exchange_rate_source,
                      exchange_rate_source_url: data.exchange_rate_source_url,
                      dinar_rate: String(data.dinar_rate),
                      cbm_price: '',
                      shared_cartons: [],
                      items: [emptyLine()],
                      initial_payment: '',
                      images: [],
                      notes: '',
                  }
                : null,
        [data],
    );

    if (isLoading) return <PageSpinner />;
    if (error || !data || !initial) return <QueryError error={error} />;

    return (
        <>
            <PageHeader title={t('admin/purchases.invoices.create_title')} breadcrumbs={[{ label: t('filament/resources/purchase_invoice.plural_label'), to: '/purchase-invoices' }, { label: t('admin.actions.create') }]} />
            <InvoiceForm
                initial={initial}
                canChangeRate={data.can_change_exchange_rate}
                canViewCostPrice={data.can_view_cost_price}
                canCreate={data.can_create_options}
                cbmLocked={false}
                paidAmount={0}
                draftKey={session?.user ? `waqt:purchase-invoice-draft:${session.user.id}` : undefined}
                bankAnswered={data.bank_answered}
                yuanBox={data.yuan_box}
            />
        </>
    );
}

export function EditPurchaseInvoicePage() {
    const t = useT();
    const { id } = useParams();
    const { data, error, isLoading } = useQuery({
        queryKey: ['record', '/purchase-invoices', id],
        queryFn: () => api.get<{ data: PurchaseInvoice; can: PageAbilities }>(`/purchase-invoices/${id}`),
    });
    const initial = useMemo(() => (data ? toState(data.data) : null), [data]);

    if (isLoading) return <PageSpinner />;
    if (error || !data || !initial) return <QueryError error={error} />;
    if (!data.data.can.update) return <QueryError error={new ApiError(403, t('admin.errors.forbidden'))} />;

    return (
        <>
            <PageHeader
                title={`${t('admin.actions.edit')}: ${data.data.name}`}
                breadcrumbs={[
                    { label: t('filament/resources/purchase_invoice.plural_label'), to: '/purchase-invoices' },
                    { label: data.data.name, to: `/purchase-invoices/${data.data.id}` },
                    { label: t('admin.actions.edit') },
                ]}
            />
            <InvoiceForm
                initial={initial}
                invoiceId={data.data.id}
                canChangeRate={data.can.edit_exchange_rate}
                canViewCostPrice={data.can.view_cost_price}
                canCreate={data.can.create_options}
                cbmLocked={data.data.cbm_price_locked}
                paidAmount={data.data.paid_amount}
            />
        </>
    );
}

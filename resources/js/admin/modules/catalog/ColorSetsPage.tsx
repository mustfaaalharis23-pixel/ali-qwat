import { useRef, useState } from 'react';
import { CircleAlert, CircleCheck, CircleX, Palette, Plus, Trash2 } from 'lucide-react';
import { api } from '../../lib/api';
import { cn, number } from '../../lib/format';
import { useCreateAnother, useForm, useSave } from '../../lib/form';
import { useT } from '../../lib/i18n';
import { CreateAnotherButton } from '../../components/CreateAnotherButton';
import { QuickCreate } from '../../components/QuickCreate';
import { Badge, Button, Field, Input, Modal } from '../../components/ui';
import { DataTable } from '../../components/DataTable';
import { PageHeader } from '../../components/PageHeader';
import { SearchSelect } from '../../components/SearchSelect';
import { useRecordActions, type Abilities } from '../../components/RecordActions';

/** The packets an item comes in (Item::PACKET_SIZES); a set fills one of them. */
const PACKET_SIZES = [20, 24];

interface SetColor {
    color_id: number;
    color: string;
    pieces: number;
    swatch: string;
}

interface ColorSet {
    id: number;
    name: string;
    pieces: number;
    colors: SetColor[];
    deleted_at: string | null;
    can: Abilities;
}

interface ColorRow {
    key: string;
    color_id: number | null;
    color_label?: string | null;
    pieces: string;
}

let nextKey = 1;
const newKey = () => `c${nextKey++}`;
const emptyRow = (): ColorRow => ({ key: newKey(), color_id: null, pieces: '' });

/** The colors of a set as small chips: a dot of the color, its name, and its pieces in one packet. */
function SetColors({ colors }: { colors: SetColor[] }) {
    return (
        <div className="flex flex-wrap gap-1.5">
            {colors.map((color) => (
                <Badge key={color.color_id} tone="gray">
                    <span className="size-2.5 shrink-0 rounded-full ring-1 ring-line" style={{ background: color.swatch }} />
                    {color.color}
                    <span className="tabular-nums">× {number(color.pieces)}</span>
                </Badge>
            ))}
        </div>
    );
}

function ColorSetForm({ set, canCreateColors, onClose }: { set: ColorSet | null; canCreateColors: boolean; onClose: () => void }) {
    const t = useT();
    const another = useCreateAnother();
    const [packet, setPacket] = useState(set?.pieces ?? PACKET_SIZES[0]);
    const initialRows = set ? set.colors.map((color) => ({ key: newKey(), color_id: color.color_id, color_label: color.color, pieces: String(color.pieces) })) : [emptyRow()];
    const form = useForm({ name: set?.name ?? '', colors: initialRows as ColorRow[] });
    const field = (name: string) => t(`filament/resources/color_set.fields.${name}`);
    const body = () => ({ name: form.values.name, colors: form.values.colors.map((row) => ({ color_id: row.color_id, pieces: Number(row.pieces) || 0 })) });
    const save = useSave((payload: ReturnType<typeof body>) => (set ? api.put(`/color-sets/${set.id}`, payload) : api.post('/color-sets', payload)), {
        invalidate: ['list', 'options'],
        success: t('admin.actions.saved'),
        onSuccess: () => another.after(onClose, () => form.setValues({ name: '', colors: [emptyRow()] })),
        onError: form.fail,
    });
    const submit = (createAnother: boolean) => {
        another.ask(createAnother);
        save.mutate(body());
    };

    const rows = form.values.colors;
    const setRows = (colors: ColorRow[]) => form.set('colors', colors);
    /** A color added from here fills the first row with no color yet, or comes in a new row. */
    const pickNewColor = (option: { value: number; label: string }) => {
        const empty = rows.find((row) => row.color_id === null);
        setRows(empty ? rows.map((row) => (row.key === empty.key ? { ...row, color_id: option.value, color_label: option.label } : row)) : [...rows, { ...emptyRow(), color_id: option.value, color_label: option.label }]);
    };
    const pieces = rows.reduce((sum, row) => sum + (Number(row.pieces) || 0), 0);
    const left = packet - pieces;
    const [tone, icon, status] =
        left > 0 ? (['warning', <CircleAlert key="left" className="size-3" />, t('filament/resources/purchase_invoice.facts.colors_left_of', { value: number(left), total: number(packet) })] as const)
        : left < 0 ? (['danger', <CircleX key="over" className="size-3" />, t('filament/resources/purchase_invoice.facts.colors_over', { value: number(-left) })] as const)
        : (['success', <CircleCheck key="full" className="size-3" />, t('filament/resources/purchase_invoice.facts.colors_full')] as const);

    return (
        <Modal
            open
            onClose={onClose}
            size="md"
            title={set ? t('admin.actions.edit') : t('admin.actions.create')}
            description={t('filament/resources/color_set.hint', { sizes: PACKET_SIZES.join(' / ') })}
            footer={
                <>
                    <Button onClick={onClose}>{t('admin.actions.cancel')}</Button>
                    {!set && <CreateAnotherButton another={another} disabled={save.isPending} onClick={() => submit(true)} />}
                    <Button variant="primary" loading={save.isPending} onClick={() => submit(false)}>
                        {t('admin.actions.save')}
                    </Button>
                </>
            }
        >
            <form
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    submit(false);
                }}
            >
                <Field label={field('name')} error={form.errors.name} required>
                    {(id) => <Input id={id} autoFocus value={form.values.name} onChange={(event) => form.set('name', event.target.value)} invalid={Boolean(form.errors.name)} />}
                </Field>

                <div className="flex flex-wrap items-center gap-3">
                    <span className="text-[13px] font-medium">{field('packet')}</span>
                    <div className="inline-flex rounded-lg bg-subtle p-1" role="radiogroup">
                        {PACKET_SIZES.map((size) => (
                            <button
                                key={size}
                                type="button"
                                role="radio"
                                aria-checked={packet === size}
                                onClick={() => setPacket(size)}
                                className={cn('rounded-md px-3 py-1 text-[13px] font-medium', packet === size ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}
                            >
                                {t('filament/resources/color_set.packet', { pieces: size })}
                            </button>
                        ))}
                    </div>
                </div>

                <div>
                    <p className="mb-1.5 text-[13px] font-medium">
                        {field('colors')}
                        <span className="ms-0.5 text-danger">*</span>
                    </p>
                    <div className="mb-2 space-y-2">
                        {rows.map((row, index) => (
                            <div key={row.key} className="flex items-start gap-2">
                                <div className="min-w-0 flex-[3]">
                                    <SearchSelect
                                        endpoint="/options/colors"
                                        value={row.color_id}
                                        initialLabel={row.color_label}
                                        clearable={false}
                                        invalid={Boolean(form.errors[`colors.${index}.color_id`])}
                                        onChange={(value, option) => setRows(rows.map((other) => (other.key === row.key ? { ...other, color_id: value === null ? null : Number(value), color_label: option?.label } : other)))}
                                    />
                                    {form.errors[`colors.${index}.color_id`] && <p className="mt-1 text-xs text-danger">{form.errors[`colors.${index}.color_id`]}</p>}
                                </div>
                                <div className="flex min-w-0 flex-[2] items-stretch" dir="ltr">
                                    <Input
                                        inputMode="numeric"
                                        value={row.pieces}
                                        invalid={Boolean(form.errors[`colors.${index}.pieces`])}
                                        onChange={(event) => setRows(rows.map((other) => (other.key === row.key ? { ...other, pieces: event.target.value.replace(/\D/g, '') } : other)))}
                                        className="min-w-0 flex-1 rounded-e-none"
                                    />
                                    <span className="flex items-center rounded-e-lg border border-s-0 border-line bg-subtle px-2.5 text-xs whitespace-nowrap text-muted">{field('pieces')}</span>
                                </div>
                                <Button size="sm" variant="ghost" className="h-9.5" icon={<Trash2 className="size-4" />} aria-label={t('admin.actions.remove')} disabled={rows.length === 1} onClick={() => setRows(rows.filter((other) => other.key !== row.key))} />
                            </div>
                        ))}
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button size="sm" icon={<Plus className="size-4" />} disabled={left <= 0} onClick={() => setRows([...rows, emptyRow()])}>
                            {t('filament/resources/purchase_invoice.actions.add_color')}
                        </Button>
                        {canCreateColors && (
                            <QuickCreate
                                endpoint="/colors"
                                title={t('admin/purchases.form.new_color')}
                                label={t('filament/resources/color.fields.name')}
                                onCreated={pickNewColor}
                                trigger={(open) => (
                                    <Button size="sm" variant="ghost" icon={<Palette className="size-4" />} onClick={open}>
                                        {t('admin/purchases.form.new_color')}
                                    </Button>
                                )}
                            />
                        )}
                        <Badge tone={tone} icon={icon}>
                            {status}
                        </Badge>
                    </div>
                    {form.errors.colors && <p className="mt-1.5 text-xs text-danger">{form.errors.colors}</p>}
                </div>
            </form>
        </Modal>
    );
}

export function ColorSetsPage() {
    const t = useT();
    const [editing, setEditing] = useState<ColorSet | null | undefined>(undefined);
    const actions = useRecordActions<ColorSet>('/color-sets', { label: (set) => set.name });
    /** Whether the user may add a color from the set's form; the list answers it with its abilities. */
    const canCreateColors = useRef(false);

    return (
        <>
            <PageHeader title={t('filament/resources/color_set.plural_label')} />
            <DataTable<ColorSet>
                endpoint="/color-sets"
                trashed
                toolbar={(response) => {
                    const can = response?.can as { create?: boolean; create_colors?: boolean } | undefined;
                    canCreateColors.current = Boolean(can?.create_colors);
                    return (
                        can?.create && (
                            <Button variant="primary" size="sm" icon={<Plus className="size-4" />} onClick={() => setEditing(null)}>
                                {t('admin.actions.new')}
                            </Button>
                        )
                    );
                }}
                defaultSort={{ column: 'name', direction: 'asc' }}
                columns={[
                    {
                        key: 'name',
                        header: t('filament/resources/color_set.fields.name'),
                        sortable: true,
                        cell: (set) => (
                            <span className="inline-flex items-center gap-2 font-medium">
                                {set.name}
                                {set.deleted_at && <Badge tone="danger">{t('admin.actions.deleted')}</Badge>}
                            </span>
                        ),
                    },
                    { key: 'colors', header: t('filament/resources/color_set.fields.colors'), cell: (set) => <SetColors colors={set.colors} /> },
                    { key: 'pieces', header: t('filament/resources/color_set.fields.packet'), sortable: true, align: 'end', cell: (set) => <span className="tabular-nums">{t('filament/resources/color_set.packet', { pieces: set.pieces })}</span> },
                ]}
                rowActions={(set) => actions.items(set, { edit: () => setEditing(set) })}
            />
            {editing !== undefined && <ColorSetForm set={editing} canCreateColors={canCreateColors.current} onClose={() => setEditing(undefined)} />}
            {actions.dialogs}
        </>
    );
}

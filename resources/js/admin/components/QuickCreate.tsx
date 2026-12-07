import { useState, type ReactNode } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { api, ApiError } from '../lib/api';
import { useSave } from '../lib/form';
import { useT } from '../lib/i18n';
import { Button, Field, Input, Modal, toast } from './ui';

/**
 * A small dialog that adds a choice of a select (a category, a color by its name; a lens power by its value), then picks it.
 * Its form sits inside another form (an invoice's, a color set's), so its submit stops here and never saves that one. body adds what is sent
 * beside the typed field, such as the colors of a line saved as a ready set; an error on them shows under the field.
 */
export function QuickCreate({
    endpoint,
    title,
    label,
    onCreated,
    field = 'name',
    numeric = false,
    optionLabel = (record) => String(record.name ?? ''),
    body = {},
    trigger,
}: {
    endpoint: string;
    title: string;
    label: string;
    onCreated: (option: { value: number; label: string }) => void;
    field?: string;
    numeric?: boolean;
    optionLabel?: (record: Record<string, unknown>) => string;
    body?: Record<string, unknown>;
    trigger?: (open: () => void) => ReactNode;
}) {
    const t = useT();
    const client = useQueryClient();
    const [open, setOpen] = useState(false);
    const [name, setName] = useState('');
    const [error, setError] = useState<string | undefined>();
    const save = useSave((value: string) => api.post<{ data: { id: number } & Record<string, unknown> }>(endpoint, { ...body, [field]: value }), {
        onSuccess: (result) => {
            client.invalidateQueries({ queryKey: ['options'] });
            client.invalidateQueries({ queryKey: ['list'] });
            onCreated({ value: result.data.id, label: optionLabel(result.data) });
            setOpen(false);
            setName('');
            setError(undefined);
        },
        onError: (failure) => {
            if (failure instanceof ApiError && failure.status === 422) setError(failure.first(field) ?? failure.first());
            else toast.error(failure instanceof ApiError ? failure.message : String(failure));
        },
    });
    return (
        <>
            {trigger ? trigger(() => setOpen(true)) : <Button size="sm" variant="ghost" className="h-9.5 shrink-0 px-2.5" icon={<Plus className="size-4" />} onClick={() => setOpen(true)} aria-label={title} title={title} />}
            <Modal
                open={open}
                onClose={() => setOpen(false)}
                size="sm"
                title={title}
                footer={
                    <>
                        <Button onClick={() => setOpen(false)}>{t('admin.actions.cancel')}</Button>
                        <Button variant="primary" loading={save.isPending} onClick={() => save.mutate(name)}>
                            {t('admin.actions.create')}
                        </Button>
                    </>
                }
            >
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        save.mutate(name);
                    }}
                >
                    <Field label={label} error={error} required>
                        {(id) => (
                            <Input
                                id={id}
                                autoFocus
                                value={name}
                                onChange={(event) => setName(event.target.value)}
                                invalid={Boolean(error)}
                                {...(numeric ? { type: 'number', step: '0.01', dir: 'ltr' } : {})}
                            />
                        )}
                    </Field>
                </form>
            </Modal>
        </>
    );
}

import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Verification } from '@/components/patients/patient-registry';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export const methodTypeLabels = {
    phone: 'Phone',
    email: 'Email',
    whatsapp: 'WhatsApp',
} as const;

export type ContactMethod = {
    id: number;
    method_type: keyof typeof methodTypeLabels;
    value: string;
    is_primary: boolean;
    verified: boolean;
    removed: boolean;
};

export type ContactPage = {
    data: ContactMethod[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type ContactFilters = {
    contact_q?: string | null;
    contact_type?: string | null;
    contact_removed?: string | boolean | null;
    contact_sort?: string | null;
    contact_direction?: string | null;
};

type Props = {
    canVerify?: boolean;
    path: string;
    contacts: ContactPage;
    filters: ContactFilters;
    /** False for readers without update permission and for closed patient records. */
    editable: boolean;
};

const selectClass = 'rounded border bg-background p-2';

export default function ContactMethods({
    path,
    contacts,
    filters,
    editable,
    canVerify = false,
}: Props) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<number | 'new' | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const form = useForm({
        method_type: 'phone' as keyof typeof methodTypeLabels,
        value: '',
        is_primary: false as boolean,
    });
    const showingRemoved = ['1', 'true', true].includes(
        filters.contact_removed ?? false,
    );
    const actions = `${path}/contact-methods`;

    function open(method?: ContactMethod) {
        form.clearErrors();
        setError('');
        form.setData({
            method_type: method?.method_type ?? 'phone',
            value: method?.value ?? '',
            is_primary: method?.is_primary ?? false,
        });
        setEditing(method?.id ?? 'new');
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        };

        if (editing === 'new') {
            form.post(actions, options);
        } else {
            form.put(`${actions}/${editing}`, options);
        }
    }

    function visit(run: (options: object) => void) {
        setError('');
        run({
            preserveScroll: true,
            onStart: () => setLoading(true),
            onError: (errors: Record<string, string>) =>
                setError(Object.values(errors).join(' ')),
            onFinish: () => setLoading(false),
        });
    }

    function remove(method: ContactMethod) {
        if (window.confirm(t('Remove this contact method?'))) {
            visit((options) =>
                router.delete(`${actions}/${method.id}`, options),
            );
        }
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        ) as Record<string, string>;
        visit((options) =>
            router.get(path, values, { ...options, preserveState: true }),
        );
    }

    return (
        <section
            className="space-y-3 border-t pt-4"
            aria-labelledby="contact-methods-title"
            aria-busy={loading}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2
                    id="contact-methods-title"
                    className="text-lg font-semibold"
                >
                    {t('Contact methods')}
                </h2>
                {editable && editing === null && (
                    <Button onClick={() => open()}>
                        {t('Add contact method')}
                    </Button>
                )}
            </div>

            {/* Keyed so the controls follow the address after a redirect drops the filters. */}
            <form
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3"
                onSubmit={search}
            >
                <label className="grid gap-1">
                    {t('Search contact methods')}
                    <Input
                        name="contact_q"
                        dir="ltr"
                        maxLength={180}
                        defaultValue={filters.contact_q ?? ''}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Type')}
                    <select
                        className={selectClass}
                        name="contact_type"
                        defaultValue={filters.contact_type ?? ''}
                    >
                        <option value="">{t('All')}</option>
                        {Object.entries(methodTypeLabels).map(
                            ([code, label]) => (
                                <option key={code} value={code}>
                                    {t(label)}
                                </option>
                            ),
                        )}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className={selectClass}
                        name="contact_sort"
                        defaultValue={filters.contact_sort ?? 'method_type'}
                    >
                        <option value="method_type">{t('Type')}</option>
                        <option value="created_at">{t('Date added')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Direction')}
                    <select
                        className={selectClass}
                        name="contact_direction"
                        defaultValue={filters.contact_direction ?? 'asc'}
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <label className="flex items-center gap-2 p-2">
                    <input
                        type="checkbox"
                        name="contact_removed"
                        value="1"
                        defaultChecked={showingRemoved}
                    />
                    {t('Show removed')}
                </label>
                <Button type="submit" variant="outline" disabled={loading}>
                    {t('Search')}
                </Button>
            </form>

            {loading && <p role="status">{t('Loading')}</p>}
            <InputError message={error} />

            {contacts.data.length === 0 ? (
                <p>{t('No contact methods found.')}</p>
            ) : (
                <ul className="space-y-2">
                    {contacts.data.map((method) => (
                        <li
                            key={method.id}
                            className="flex flex-wrap items-center justify-between gap-2 rounded border p-3"
                        >
                            <span className="min-w-0">
                                <span className="font-medium">
                                    {t(methodTypeLabels[method.method_type])}
                                </span>{' '}
                                <bdi dir="ltr" className="break-all">
                                    {method.value}
                                </bdi>
                                {method.is_primary && (
                                    <span className="ms-2 text-sm">
                                        ({t('Primary')})
                                    </span>
                                )}
                            </span>
                            {!method.removed && (
                                <Verification
                                    key={method.id}
                                    url={`${actions}/${method.id}`}
                                    verified={method.verified}
                                    canVerify={canVerify && editable}
                                />
                            )}
                            {editable && (
                                <span className="flex flex-wrap gap-2">
                                    {method.removed ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={loading}
                                            onClick={() =>
                                                visit((options) =>
                                                    router.patch(
                                                        `${actions}/${method.id}/restore`,
                                                        {},
                                                        options,
                                                    ),
                                                )
                                            }
                                        >
                                            {t('Restore')}
                                        </Button>
                                    ) : (
                                        <>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={loading}
                                                onClick={() => open(method)}
                                            >
                                                {t('Edit')}
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="destructive"
                                                disabled={loading}
                                                onClick={() => remove(method)}
                                            >
                                                {t('Remove')}
                                            </Button>
                                        </>
                                    )}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            <div className="flex gap-3">
                {contacts.prev_page_url && (
                    <Button
                        variant="outline"
                        onClick={() =>
                            visit((options) =>
                                router.get(
                                    contacts.prev_page_url!,
                                    {},
                                    options,
                                ),
                            )
                        }
                    >
                        {t('Previous')}
                    </Button>
                )}
                {contacts.next_page_url && (
                    <Button
                        variant="outline"
                        onClick={() =>
                            visit((options) =>
                                router.get(
                                    contacts.next_page_url!,
                                    {},
                                    options,
                                ),
                            )
                        }
                    >
                        {t('Next')}
                    </Button>
                )}
            </div>

            {editable && editing !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <label className="grid gap-1">
                        {t('Type')}
                        <select
                            className={selectClass}
                            value={form.data.method_type}
                            onChange={(event) =>
                                form.setData(
                                    'method_type',
                                    event.target
                                        .value as keyof typeof methodTypeLabels,
                                )
                            }
                        >
                            {Object.entries(methodTypeLabels).map(
                                ([code, label]) => (
                                    <option key={code} value={code}>
                                        {t(label)}
                                    </option>
                                ),
                            )}
                        </select>
                        <InputError message={form.errors.method_type} />
                    </label>
                    <label className="grid gap-1">
                        {t('Contact value')}
                        <Input
                            dir="ltr"
                            required
                            maxLength={180}
                            autoComplete="off"
                            value={form.data.value}
                            onChange={(event) =>
                                form.setData('value', event.target.value)
                            }
                        />
                        <InputError message={form.errors.value} />
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_primary}
                            onChange={(event) =>
                                form.setData('is_primary', event.target.checked)
                            }
                        />
                        {t('Primary')}
                    </label>
                    <InputError
                        message={Object.entries(form.errors)
                            .filter(
                                ([field]) =>
                                    !['method_type', 'value'].includes(field),
                            )
                            .map(([, message]) => message)
                            .join(' ')}
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={() => setEditing(null)}
                        >
                            {t('Cancel')}
                        </Button>
                    </div>
                </form>
            )}
        </section>
    );
}

import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export const contactTypeLabels = {
    relative: 'Relative',
    guardian: 'Guardian',
    caregiver: 'Caregiver',
    other: 'Other',
} as const;

export const relationshipLabels = {
    parent: 'Parent',
    spouse: 'Spouse',
    child: 'Child',
    sibling: 'Sibling',
    grandparent: 'Grandparent',
    grandchild: 'Grandchild',
    other_relative: 'Other relative',
    legal_guardian: 'Legal guardian',
    friend: 'Friend',
    other: 'Other',
} as const;

export type PatientContact = {
    id: number;
    contact_name: string;
    relationship: keyof typeof relationshipLabels;
    contact_type: keyof typeof contactTypeLabels;
    phone: string | null;
    email: string | null;
    is_emergency: boolean;
    is_primary: boolean;
    removed: boolean;
};

export type PatientContactPage = {
    data: PatientContact[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type PatientContactFilters = {
    pc_q?: string | null;
    pc_type?: string | null;
    pc_emergency?: string | boolean | null;
    pc_removed?: string | boolean | null;
    pc_sort?: string | null;
    pc_direction?: string | null;
};

type Props = {
    path: string;
    contacts: PatientContactPage;
    filters: PatientContactFilters;
    /** False for readers without update permission and for closed patient records. */
    editable: boolean;
};

const selectClass = 'rounded border bg-background p-2';
const isOn = (value: string | boolean | null | undefined) =>
    ['1', 'true', true].includes(value ?? false);

const blank = {
    contact_name: '',
    relationship: 'other_relative' as keyof typeof relationshipLabels,
    contact_type: 'relative' as keyof typeof contactTypeLabels,
    phone: '',
    email: '',
    is_emergency: false as boolean,
    is_primary: false as boolean,
};

export default function PatientContacts({
    path,
    contacts,
    filters,
    editable,
}: Props) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<number | 'new' | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const form = useForm(blank);
    const actions = `${path}/contacts`;

    function open(contact?: PatientContact) {
        form.clearErrors();
        setError('');
        form.setData(
            contact
                ? {
                      contact_name: contact.contact_name,
                      relationship: contact.relationship,
                      contact_type: contact.contact_type,
                      phone: contact.phone ?? '',
                      email: contact.email ?? '',
                      is_emergency: contact.is_emergency,
                      is_primary: contact.is_primary,
                  }
                : blank,
        );
        setEditing(contact?.id ?? 'new');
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

    function remove(contact: PatientContact) {
        if (window.confirm(t('Remove this contact?'))) {
            visit((options) =>
                router.delete(`${actions}/${contact.id}`, options),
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

    const field = (name: keyof typeof blank) => form.errors[name];

    return (
        <section
            className="space-y-3 border-t pt-4"
            aria-labelledby="patient-contacts-title"
            aria-busy={loading}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2
                    id="patient-contacts-title"
                    className="text-lg font-semibold"
                >
                    {t('Contacts and emergency contacts')}
                </h2>
                {editable && editing === null && (
                    <Button onClick={() => open()}>{t('Add contact')}</Button>
                )}
            </div>

            {/* Keyed so the controls follow the address after a redirect drops the filters. */}
            <form
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3"
                onSubmit={search}
            >
                <label className="grid gap-1">
                    {t('Search contacts')}
                    <Input
                        name="pc_q"
                        maxLength={180}
                        defaultValue={filters.pc_q ?? ''}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Type')}
                    <select
                        className={selectClass}
                        name="pc_type"
                        defaultValue={filters.pc_type ?? ''}
                    >
                        <option value="">{t('All')}</option>
                        {Object.entries(contactTypeLabels).map(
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
                        name="pc_sort"
                        defaultValue={filters.pc_sort ?? 'contact_name'}
                    >
                        <option value="contact_name">{t('Name')}</option>
                        <option value="created_at">{t('Date added')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Direction')}
                    <select
                        className={selectClass}
                        name="pc_direction"
                        defaultValue={filters.pc_direction ?? 'asc'}
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <label className="flex items-center gap-2 p-2">
                    <input
                        type="checkbox"
                        name="pc_emergency"
                        value="1"
                        defaultChecked={isOn(filters.pc_emergency)}
                    />
                    {t('Emergency contacts only')}
                </label>
                <label className="flex items-center gap-2 p-2">
                    <input
                        type="checkbox"
                        name="pc_removed"
                        value="1"
                        defaultChecked={isOn(filters.pc_removed)}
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
                <p>{t('No contacts found.')}</p>
            ) : (
                <ul className="space-y-2">
                    {contacts.data.map((contact) => (
                        <li
                            key={contact.id}
                            className="flex flex-wrap items-center justify-between gap-2 rounded border p-3"
                        >
                            <span className="min-w-0 space-y-1">
                                <span className="block">
                                    <span className="font-medium">
                                        {contact.contact_name}
                                    </span>
                                    {contact.is_primary && (
                                        <span className="ms-2 text-sm">
                                            ({t('Primary contact')})
                                        </span>
                                    )}
                                    {contact.is_emergency && (
                                        <span className="ms-2 text-sm font-medium text-red-700 dark:text-red-300">
                                            {t('Emergency')}
                                        </span>
                                    )}
                                </span>
                                <span className="block text-sm text-muted-foreground">
                                    {t(
                                        relationshipLabels[
                                            contact.relationship
                                        ],
                                    )}
                                    {' · '}
                                    {t(contactTypeLabels[contact.contact_type])}
                                </span>
                                <span className="block text-sm">
                                    {contact.phone && (
                                        <bdi dir="ltr" className="me-3">
                                            {contact.phone}
                                        </bdi>
                                    )}
                                    {contact.email && (
                                        <bdi dir="ltr" className="break-all">
                                            {contact.email}
                                        </bdi>
                                    )}
                                </span>
                            </span>
                            {editable && (
                                <span className="flex flex-wrap gap-2">
                                    {contact.removed ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={loading}
                                            onClick={() =>
                                                visit((options) =>
                                                    router.patch(
                                                        `${actions}/${contact.id}/restore`,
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
                                                onClick={() => open(contact)}
                                            >
                                                {t('Edit')}
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="destructive"
                                                disabled={loading}
                                                onClick={() => remove(contact)}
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
                        {t('Name')}
                        <Input
                            required
                            maxLength={180}
                            autoComplete="off"
                            value={form.data.contact_name}
                            onChange={(event) =>
                                form.setData('contact_name', event.target.value)
                            }
                        />
                        <InputError message={field('contact_name')} />
                    </label>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="grid gap-1">
                            {t('Relationship')}
                            <select
                                className={selectClass}
                                value={form.data.relationship}
                                onChange={(event) =>
                                    form.setData(
                                        'relationship',
                                        event.target
                                            .value as keyof typeof relationshipLabels,
                                    )
                                }
                            >
                                {Object.entries(relationshipLabels).map(
                                    ([code, label]) => (
                                        <option key={code} value={code}>
                                            {t(label)}
                                        </option>
                                    ),
                                )}
                            </select>
                            <InputError message={field('relationship')} />
                        </label>
                        <label className="grid gap-1">
                            {t('Type')}
                            <select
                                className={selectClass}
                                value={form.data.contact_type}
                                onChange={(event) =>
                                    form.setData(
                                        'contact_type',
                                        event.target
                                            .value as keyof typeof contactTypeLabels,
                                    )
                                }
                            >
                                {Object.entries(contactTypeLabels).map(
                                    ([code, label]) => (
                                        <option key={code} value={code}>
                                            {t(label)}
                                        </option>
                                    ),
                                )}
                            </select>
                            <InputError message={field('contact_type')} />
                        </label>
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="grid gap-1">
                            {t('Phone')}
                            <Input
                                dir="ltr"
                                type="tel"
                                inputMode="tel"
                                maxLength={40}
                                autoComplete="off"
                                placeholder="+93 700 000 000"
                                value={form.data.phone}
                                onChange={(event) =>
                                    form.setData('phone', event.target.value)
                                }
                            />
                            <InputError message={field('phone')} />
                        </label>
                        <label className="grid gap-1">
                            {t('Email')}
                            <Input
                                dir="ltr"
                                type="email"
                                maxLength={254}
                                autoComplete="off"
                                value={form.data.email}
                                onChange={(event) =>
                                    form.setData('email', event.target.value)
                                }
                            />
                            <InputError message={field('email')} />
                        </label>
                    </div>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_emergency}
                            onChange={(event) =>
                                form.setData(
                                    'is_emergency',
                                    event.target.checked,
                                )
                            }
                        />
                        {t('Emergency contact')}
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_primary}
                            onChange={(event) =>
                                form.setData('is_primary', event.target.checked)
                            }
                        />
                        {t('Primary contact')}
                    </label>
                    <InputError
                        message={Object.entries(form.errors)
                            .filter(
                                ([name]) =>
                                    ![
                                        'contact_name',
                                        'relationship',
                                        'contact_type',
                                        'phone',
                                        'email',
                                    ].includes(name),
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

import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

type Entity = {
    id: number;
    legal_name: string;
};
type Registration = {
    id: number;
    clinic_id: number;
    legal_entity_id: number;
    legal_entity: Entity & {
        registration_status: 'draft' | 'registered' | 'retired';
    };
    tax_type: string;
    valid_from: string;
    valid_until: string | null;
};
type Filters = {
    q: string;
    status: string;
    sort: string;
    dir: string;
    per_page: number;
};

const selectClass =
    'h-9 min-w-0 max-w-full rounded-md border bg-background px-2';

export default function TaxRegistrationsIndex({
    registrations,
    filters,
    clinic,
    eligibleEntities,
    abilities,
}: {
    registrations: Paginated<Registration>;
    filters: Filters;
    clinic: { id: number; name: string };
    eligibleEntities: Entity[];
    abilities: { view: boolean; create: boolean; update: boolean };
}) {
    const { t, direction } = useTrans();
    const [creating, setCreating] = useState(false);
    const [closing, setClosing] = useState<Registration | null>(null);
    const [loading, setLoading] = useState(false);
    const url = `/clinic/${clinic.id}/legal-entity-tax-registrations`;
    const navigation = {
        onStart: () => setLoading(true),
        onFinish: () => setLoading(false),
    };
    if (!abilities.view) {
        return (
            <p role="alert" dir={direction}>
                {t('Access denied')}
            </p>
        );
    }
    const columns = ['Legal name', 'Tax type', 'Valid from', 'Valid until'];

    return (
        <div className="module-index" dir={direction} aria-busy={loading}>
            <Head title={t('Legal entity tax registrations')} />
            <div className="flex flex-wrap justify-between gap-3">
                <Heading
                    title={t('Legal entity tax registrations')}
                    description={clinic.name}
                />
                {abilities.create && eligibleEntities.length > 0 && (
                    <Button onClick={() => setCreating(true)}>
                        {t('Add tax registration')}
                    </Button>
                )}
            </div>
            {!abilities.create && !abilities.update && <p>{t('Read-only')}</p>}
            {abilities.create && !eligibleEntities.length && (
                <p role="status">
                    {t('Choose a registered legal entity in an open clinic.')}
                </p>
            )}
            {loading && <p role="status">{t('Loading…')}</p>}
            <form
                action={url}
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(
                        url,
                        Object.fromEntries(new FormData(event.currentTarget)),
                        navigation,
                    );
                }}
            >
                <label className="grid min-w-0 gap-1">
                    {t('Search by legal name or tax type')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={100}
                    />
                </label>
                <label className="grid min-w-0 gap-1">
                    {t('Status')}
                    <select
                        name="status"
                        className={selectClass}
                        defaultValue={filters.status}
                    >
                        <option value="">{t('All')}</option>
                        <option value="effective">{t('Effective')}</option>
                        <option value="scheduled">{t('Scheduled')}</option>
                        <option value="expired">{t('Expired')}</option>
                    </select>
                </label>
                <label className="grid min-w-0 gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        className={selectClass}
                        defaultValue={filters.sort}
                    >
                        <option value="valid_from">{t('Valid from')}</option>
                        <option value="valid_until">{t('Valid until')}</option>
                        <option value="tax_type">{t('Tax type')}</option>
                    </select>
                </label>
                <label className="grid min-w-0 gap-1">
                    {t('Sort direction')}
                    <select
                        name="dir"
                        className={selectClass}
                        defaultValue={filters.dir}
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <label className="grid min-w-0 gap-1">
                    {t('Rows per page')}
                    <select
                        name="per_page"
                        className={selectClass}
                        defaultValue={filters.per_page}
                    >
                        {[10, 25, 50].map((size) => (
                            <option value={size} key={size}>
                                {size}
                            </option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={loading}>
                    {t('Apply filters')}
                </Button>
            </form>
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                ...columns,
                                ...(abilities.update ? ['Actions'] : []),
                            ].map((name) => (
                                <th
                                    key={name}
                                    scope="col"
                                    className="p-3 text-start"
                                >
                                    {t(name)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {registrations.data.map((row) => (
                            <tr className="border-t" key={row.id}>
                                <td className="p-3">
                                    <bdi>{row.legal_entity.legal_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.tax_type}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.valid_from}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.valid_until ?? '—'}
                                    </bdi>
                                </td>
                                {abilities.update && (
                                    <td className="p-3">
                                        {row.valid_until === null &&
                                            row.legal_entity
                                                .registration_status ===
                                                'registered' && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setClosing(row)
                                                    }
                                                >
                                                    {t('End tax registration')}
                                                </Button>
                                            )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {registrations.data.length === 0 && (
                            <tr>
                                <td
                                    className="p-3"
                                    colSpan={abilities.update ? 5 : 4}
                                >
                                    {t('No tax registrations found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                className="flex flex-wrap items-center gap-3"
                aria-label={t('Pagination')}
            >
                <span>
                    {t('Page :page of :total', {
                        page: registrations.current_page,
                        total: registrations.last_page,
                    })}
                </span>
                {registrations.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link
                            {...navigation}
                            href={registrations.prev_page_url}
                        >
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {registrations.next_page_url && (
                    <Button asChild variant="outline">
                        <Link
                            {...navigation}
                            href={registrations.next_page_url}
                        >
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
            {creating && abilities.create && (
                <CreateRegistration
                    key={clinic.id}
                    url={url}
                    entities={eligibleEntities}
                    dismiss={() => setCreating(false)}
                />
            )}
            {closing && abilities.update && (
                <CloseRegistration
                    url={url}
                    registration={closing}
                    dismiss={() => setClosing(null)}
                />
            )}
        </div>
    );
}

function CreateRegistration({
    url,
    entities,
    dismiss,
}: {
    url: string;
    entities: Entity[];
    dismiss: () => void;
}) {
    const { t, direction } = useTrans();
    const [entityId, setEntityId] = useState('');
    const form = useForm({
        tax_type: '',
        tax_number: '',
        valid_from: '',
        valid_until: '',
    });
    const errors: Record<string, string | undefined> = form.errors;
    const entity = entities.find(({ id }) => String(id) === entityId);

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && dismiss()}
        >
            <DialogContent
                className="max-h-[90vh] overflow-y-auto"
                dir={direction}
                aria-describedby={undefined}
            >
                <DialogTitle>{t('Add tax registration')}</DialogTitle>
                <form
                    className="grid min-w-0 gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (entity && !form.processing) {
                            form.post(`${url}/${entity.id}`, {
                                preserveScroll: true,
                                onSuccess: dismiss,
                                onFinish: () => form.reset('tax_number'),
                            });
                        }
                    }}
                >
                    <label className="grid min-w-0 gap-1">
                        {t('Legal entity')}
                        <select
                            required
                            className={selectClass}
                            value={entityId}
                            onChange={(event) =>
                                setEntityId(event.currentTarget.value)
                            }
                        >
                            <option value="">
                                {t('Choose a legal entity')}
                            </option>
                            {entities.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.legal_name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.legal_entity} />
                    <label className="grid min-w-0 gap-1">
                        {t('Tax type')}
                        <Input
                            required
                            maxLength={40}
                            pattern="[A-Za-z][A-Za-z0-9_]*"
                            dir="ltr"
                            value={form.data.tax_type}
                            onChange={(event) =>
                                form.setData(
                                    'tax_type',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.tax_type} />
                    <label className="grid min-w-0 gap-1">
                        {t('Tax number')}
                        <Input
                            required
                            dir="ltr"
                            type="password"
                            autoComplete="new-password"
                            maxLength={255}
                            value={form.data.tax_number}
                            onChange={(event) =>
                                form.setData(
                                    'tax_number',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.tax_number} />
                    <label className="grid min-w-0 gap-1">
                        {t('Valid from')}
                        <Input
                            required
                            dir="ltr"
                            type="date"
                            value={form.data.valid_from}
                            onChange={(event) =>
                                form.setData(
                                    'valid_from',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.valid_from} />
                    <label className="grid min-w-0 gap-1">
                        {t('Valid until')}
                        <Input
                            dir="ltr"
                            type="date"
                            min={form.data.valid_from || undefined}
                            value={form.data.valid_until}
                            onChange={(event) =>
                                form.setData(
                                    'valid_until',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.valid_until} />
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? t('Saving…') : t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function CloseRegistration({
    url,
    registration,
    dismiss,
}: {
    url: string;
    registration: Registration;
    dismiss: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({ valid_until: '' });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && dismiss()}
        >
            <DialogContent
                className="max-h-[90vh] overflow-y-auto"
                dir={direction}
                aria-describedby={undefined}
            >
                <DialogTitle>{t('End tax registration')}</DialogTitle>
                <form
                    className="grid min-w-0 gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!form.processing) {
                            form.patch(
                                `${url}/${registration.legal_entity_id}/${registration.id}/close`,
                                {
                                    preserveScroll: true,
                                    onSuccess: dismiss,
                                },
                            );
                        }
                    }}
                >
                    <p className="text-sm break-words">
                        <bdi>{registration.legal_entity.legal_name}</bdi> ·{' '}
                        <bdi dir="ltr">{registration.tax_type}</bdi>
                    </p>
                    <label className="grid min-w-0 gap-1">
                        {t('Valid until')}
                        <Input
                            required
                            dir="ltr"
                            type="date"
                            min={registration.valid_from}
                            value={form.data.valid_until}
                            onChange={(event) =>
                                form.setData(
                                    'valid_until',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError
                        message={errors.valid_until ?? errors.legal_entity}
                    />
                    <Button type="submit" disabled={form.processing}>
                        {form.processing
                            ? t('Saving…')
                            : t('End tax registration')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

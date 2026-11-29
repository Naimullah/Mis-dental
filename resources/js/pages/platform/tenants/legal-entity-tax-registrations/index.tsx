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
    clinic_id: number;
    legal_name: string;
    clinic: { id: number; name: string };
};
type Registration = {
    id: number;
    clinic_id: number;
    legal_entity_id: number;
    legal_entity: Entity & {
        registration_status: 'draft' | 'registered' | 'retired';
        clinic: Entity['clinic'] & { status: string };
    };
    tax_type: string;
    valid_from: string;
    valid_until: string | null;
};
type Filters = {
    q: string;
    clinic: number | '';
    status: string;
    sort: string;
    dir: string;
    per_page: number;
};

const url = '/platform/tenants/legal-entity-tax-registrations';
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function TaxRegistrationsIndex({
    registrations,
    filters,
    clinics,
    eligibleEntities,
    canManage,
}: {
    registrations: Paginated<Registration>;
    filters: Filters;
    clinics: Entity['clinic'][];
    eligibleEntities: Entity[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [creating, setCreating] = useState(false);
    const [closing, setClosing] = useState<Registration | null>(null);
    const columns = [
        'Legal name',
        'Clinic',
        'Tax type',
        'Valid from',
        'Valid until',
    ];

    return (
        <div className="space-y-4 p-4" dir={direction}>
            <Head title={t('Legal entity tax registrations')} />
            <div className="flex flex-wrap justify-between gap-3">
                <Heading title={t('Legal entity tax registrations')} />
                {canManage && eligibleEntities.length > 0 && (
                    <Button onClick={() => setCreating(true)}>
                        {t('Add tax registration')}
                    </Button>
                )}
            </div>
            <form
                action={url}
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(
                        url,
                        Object.fromEntries(new FormData(event.currentTarget)),
                    );
                }}
            >
                <label className="grid gap-1">
                    {t('Search by legal name or tax type')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={100}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Clinic')}
                    <select
                        name="clinic"
                        className={selectClass}
                        defaultValue={filters.clinic}
                    >
                        <option value="">{t('All')}</option>
                        {clinics.map((clinic) => (
                            <option key={clinic.id} value={clinic.id}>
                                {clinic.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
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
                <label className="grid gap-1">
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
                <label className="grid gap-1">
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
                <label className="grid gap-1">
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
                <Button type="submit">{t('Apply filters')}</Button>
            </form>
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                ...columns,
                                ...(canManage ? ['Actions'] : []),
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
                                    <bdi>{row.legal_entity.clinic.name}</bdi>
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
                                {canManage && (
                                    <td className="p-3">
                                        {row.valid_until === null &&
                                            row.legal_entity
                                                .registration_status ===
                                                'registered' &&
                                            row.legal_entity.clinic.status !==
                                                'closed' && (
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
                                <td className="p-3" colSpan={canManage ? 6 : 5}>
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
                        <Link href={registrations.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {registrations.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={registrations.next_page_url}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
            {creating && (
                <CreateRegistration
                    entities={eligibleEntities}
                    dismiss={() => setCreating(false)}
                />
            )}
            {closing && (
                <CloseRegistration
                    registration={closing}
                    dismiss={() => setClosing(null)}
                />
            )}
        </div>
    );
}

function CreateRegistration({
    entities,
    dismiss,
}: {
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
            <DialogContent dir={direction} aria-describedby={undefined}>
                <DialogTitle>{t('Add tax registration')}</DialogTitle>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (entity && !form.processing) {
                            form.post(
                                `${url}/${entity.clinic_id}/${entity.id}`,
                                {
                                    preserveScroll: true,
                                    onSuccess: dismiss,
                                    onFinish: () => form.reset('tax_number'),
                                },
                            );
                        }
                    }}
                >
                    <label className="grid gap-1">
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
                                    {option.legal_name} ({option.clinic.name})
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.legal_entity} />
                    <label className="grid gap-1">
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
                    <label className="grid gap-1">
                        {t('Tax number')}
                        <Input
                            required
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
                    <label className="grid gap-1">
                        {t('Valid from')}
                        <Input
                            required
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
                    <label className="grid gap-1">
                        {t('Valid until')}
                        <Input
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
                        {t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function CloseRegistration({
    registration,
    dismiss,
}: {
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
            <DialogContent dir={direction} aria-describedby={undefined}>
                <DialogTitle>{t('End tax registration')}</DialogTitle>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!form.processing) {
                            form.patch(
                                `${url}/${registration.clinic_id}/${registration.legal_entity_id}/${registration.id}/close`,
                                {
                                    preserveScroll: true,
                                    onSuccess: dismiss,
                                },
                            );
                        }
                    }}
                >
                    <label className="grid gap-1">
                        {t('Valid until')}
                        <Input
                            required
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
                        {t('End tax registration')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

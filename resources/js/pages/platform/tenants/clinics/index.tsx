import { Head, Link, router, setLayoutProps } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Building2,
    Eye,
    FileSpreadsheet,
    FileText,
    Pencil,
    Plus,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    CLINICS_URL,
    ClinicFormDialog,
} from '@/components/clinics/clinic-form-dialog';
import { ClinicTranslationDialog } from '@/components/clinics/clinic-translation-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/lib/i18n';
import type {
    ClinicAction,
    ClinicFilters,
    ClinicRow,
    ClinicStatus,
    ClinicTranslationLocale,
    LanguageOption,
    Option,
} from '@/types/clinic';
import type { Paginated } from '@/types/currency';

type Props = {
    clinics: Paginated<ClinicRow>;
    filters: ClinicFilters;
    statusOptions: Option[];
    facilityTypeOptions: Option[];
    ownershipTypeOptions: Option[];
    languageOptions: LanguageOption[];
    canCreate: boolean;
    canUpdate: boolean;
    canManageSupportedLocales?: boolean;
    canViewDentists?: boolean;
    canViewEmployees?: boolean;
    canViewDepartments?: boolean;
    canViewAnnouncements?: boolean;
    canViewCrossBorderApprovals?: boolean;
    canViewSubscriptions?: boolean;
    canViewUiTranslations?: boolean;
    canViewSupportedLocales?: boolean;
    canTranslate?: boolean;
    translationLocales?: ClinicTranslationLocale[];
    exportsAvailable: { xlsx: boolean; pdf: boolean };
};

const PER_PAGE = [10, 25, 50, 100];

/** Button label of each named status change. */
const ACTION_LABEL: Record<ClinicAction, string> = {
    activate: 'Activate',
    suspend: 'Suspend',
    reactivate: 'Reactivate',
    close: 'Close clinic',
};

export default function ClinicsIndex({
    clinics,
    filters,
    statusOptions,
    facilityTypeOptions,
    ownershipTypeOptions,
    languageOptions,
    canCreate,
    canUpdate,
    canManageSupportedLocales = false,
    canViewDentists = false,
    canViewEmployees = false,
    canViewDepartments = false,
    canViewAnnouncements = false,
    canViewCrossBorderApprovals = false,
    canViewSubscriptions = false,
    canViewUiTranslations = false,
    canViewSupportedLocales = false,
    canTranslate = false,
    translationLocales = [],
    exportsAvailable,
}: Props) {
    const { t } = useTrans();
    const [search, setSearch] = useState(filters.q);
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<ClinicRow | null>(null);
    const [viewing, setViewing] = useState<ClinicRow | null>(null);
    const [translating, setTranslating] = useState<ClinicRow | null>(null);
    const [statusChange, setStatusChange] = useState<{
        clinic: ClinicRow;
        action: ClinicAction;
    } | null>(null);
    const [loading, setLoading] = useState(false);
    const [statusError, setStatusError] = useState('');
    const [changing, setChanging] = useState(false);

    useEffect(() => {
        setLayoutProps({
            breadcrumbs: [
                { title: t('Tenants'), href: CLINICS_URL },
                { title: t('Clinics'), href: CLINICS_URL },
            ],
        });
    }, [t]);

    const visit = (changes: Partial<ClinicFilters>) =>
        router.get(
            CLINICS_URL,
            { ...filters, ...changes },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );

    useEffect(() => {
        if (search.trim() === filters.q) {
            return;
        }

        const timer = window.setTimeout(() => visit({ q: search.trim() }), 300);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const label = (options: Option[], value: string) =>
        options.find((option) => option.value === value)?.label ?? value;
    const languageName = (code: string) =>
        languageOptions.find((language) => language.code === code)?.name ??
        code;

    const statusBadge = (status: ClinicStatus) => (
        <Badge
            variant={
                status === 'active'
                    ? 'default'
                    : status === 'closed'
                      ? 'secondary'
                      : 'outline'
            }
        >
            {label(statusOptions, status)}
        </Badge>
    );

    const sortHeader = (column: ClinicFilters['sort'], text: string) => {
        const active = filters.sort === column;
        const Icon = !active
            ? ArrowUpDown
            : filters.dir === 'asc'
              ? ArrowUp
              : ArrowDown;

        return (
            <th
                scope="col"
                className="px-3 py-2 text-start font-medium"
                aria-sort={
                    active
                        ? filters.dir === 'asc'
                            ? 'ascending'
                            : 'descending'
                        : 'none'
                }
            >
                <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-foreground"
                    title={t('Sort by :column', { column: text })}
                    onClick={() =>
                        visit({
                            sort: column,
                            dir:
                                active && filters.dir === 'asc'
                                    ? 'desc'
                                    : 'asc',
                        })
                    }
                >
                    {text}
                    <Icon className="size-3.5" aria-hidden />
                </button>
            </th>
        );
    };

    const confirmStatus = () => {
        if (!statusChange) {
            return;
        }

        setChanging(true);
        setStatusError('');
        router.patch(
            `${CLINICS_URL}/${statusChange.clinic.id}/${statusChange.action}`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setStatusChange(null),
                onError: (errors) =>
                    setStatusError(Object.values(errors).join(' ')),
                onFinish: () => setChanging(false),
            },
        );
    };

    const actions = (clinic: ClinicRow) => (
        <div className="flex flex-wrap gap-2">
            <Button
                variant="outline"
                size="sm"
                onClick={() => setViewing(clinic)}
            >
                <Eye aria-hidden />
                {t('View')}
            </Button>
            <Button variant="outline" size="sm" asChild>
                <Link href={`${CLINICS_URL}/${clinic.id}/branches`}>
                    <Building2 aria-hidden />
                    {t('Branches')}
                </Link>
            </Button>
            {canViewDentists && (
                <Button variant="outline" size="sm" asChild>
                    <Link href={`${CLINICS_URL}/${clinic.id}/dentists`}>
                        {t('Dentists')}
                    </Link>
                </Button>
            )}
            {canViewEmployees && (
                <Button variant="outline" size="sm" asChild>
                    <Link href={`${CLINICS_URL}/${clinic.id}/employees`}>
                        {t('Employees')}
                    </Link>
                </Button>
            )}
            {canViewDepartments && (
                <Button variant="outline" size="sm" asChild>
                    <Link href={`${CLINICS_URL}/${clinic.id}/departments`}>
                        {t('Departments')}
                    </Link>
                </Button>
            )}
            {canViewAnnouncements && (
                <Button variant="outline" size="sm" asChild>
                    <Link href={`${CLINICS_URL}/${clinic.id}/announcements`}>
                        {t('Announcements')}
                    </Link>
                </Button>
            )}
            {canViewCrossBorderApprovals && (
                <Button variant="outline" size="sm" asChild>
                    <Link
                        href={`${CLINICS_URL}/${clinic.id}/cross-border-approvals`}
                    >
                        {t('Cross-border approvals')}
                    </Link>
                </Button>
            )}
            {canViewSubscriptions && (
                <Button variant="outline" size="sm" asChild>
                    <Link href={`${CLINICS_URL}/${clinic.id}/subscriptions`}>
                        {t('Clinic subscriptions')}
                    </Link>
                </Button>
            )}
            {canViewUiTranslations && (
                <Button variant="outline" size="sm" asChild>
                    <Link href={`${CLINICS_URL}/${clinic.id}/ui-translations`}>
                        {t('Interface translations')}
                    </Link>
                </Button>
            )}
            {canViewSupportedLocales && (
                <Button variant="outline" size="sm" asChild>
                    <Link
                        href={`${CLINICS_URL}/${clinic.id}/supported-locales`}
                    >
                        {t('Supported languages')}
                    </Link>
                </Button>
            )}
            {canUpdate && clinic.status !== 'closed' && (
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setEditing(clinic)}
                >
                    <Pencil aria-hidden />
                    {t('Edit')}
                </Button>
            )}
            {canTranslate &&
                clinic.status !== 'closed' &&
                (translationLocales.some((locale) => locale.is_active) ||
                    Boolean(clinic.translations?.length)) && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setTranslating(clinic)}
                    >
                        {t('Translations')}
                    </Button>
                )}
            {canUpdate &&
                clinic.allowed_actions.map((action) => (
                    <Button
                        key={action}
                        variant={action === 'close' ? 'ghost' : 'outline'}
                        size="sm"
                        onClick={() => {
                            setStatusError('');
                            setStatusChange({ clinic, action });
                        }}
                    >
                        {t(ACTION_LABEL[action])}
                    </Button>
                ))}
        </div>
    );

    const exportQuery = new URLSearchParams({
        q: filters.q,
        status: filters.status,
        facility_type: filters.facility_type,
        ownership_type: filters.ownership_type,
        sort: filters.sort,
        dir: filters.dir,
    }).toString();

    const filterSelect = (
        value: string,
        onChange: (value: string) => void,
        ariaLabel: string,
        allLabel: string,
        options: Option[],
    ) => (
        <Select value={value} onValueChange={onChange}>
            <SelectTrigger className="sm:w-44" aria-label={ariaLabel}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="all">{allLabel}</SelectItem>
                {options.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return (
        <>
            <Head title={t('Clinics')} />

            <div className="flex flex-col gap-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title={t('Clinics')}
                        description={t(
                            'Clinics are the tenants of the system. New clinics start as drafts and are never deleted; close them instead.',
                        )}
                    />
                    <div className="flex flex-wrap gap-2">
                        {exportsAvailable.xlsx && (
                            <Button variant="outline" asChild>
                                <a
                                    href={`${CLINICS_URL}/export/xlsx?${exportQuery}`}
                                >
                                    <FileSpreadsheet aria-hidden />
                                    {t('Export Excel')}
                                </a>
                            </Button>
                        )}
                        {exportsAvailable.pdf && (
                            <Button variant="outline" asChild>
                                <a
                                    href={`${CLINICS_URL}/export/pdf?${exportQuery}`}
                                >
                                    <FileText aria-hidden />
                                    {t('Export PDF')}
                                </a>
                            </Button>
                        )}
                        {canCreate && (
                            <Button onClick={() => setCreating(true)}>
                                <Plus aria-hidden />
                                {t('Add clinic')}
                            </Button>
                        )}
                    </div>
                </div>

                <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <Input
                        type="search"
                        dir="auto"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={t('Search by code or name')}
                        aria-label={t('Search by code or name')}
                        className="sm:max-w-xs"
                        maxLength={100}
                    />
                    {filterSelect(
                        filters.status,
                        (value) =>
                            visit({ status: value as ClinicFilters['status'] }),
                        t('Status'),
                        t('All statuses'),
                        statusOptions,
                    )}
                    {filterSelect(
                        filters.facility_type,
                        (value) => visit({ facility_type: value }),
                        t('Facility type'),
                        t('All facility types'),
                        facilityTypeOptions,
                    )}
                    {filterSelect(
                        filters.ownership_type,
                        (value) => visit({ ownership_type: value }),
                        t('Ownership'),
                        t('All ownership types'),
                        ownershipTypeOptions,
                    )}
                </div>

                {loading && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {t('Loading…')}
                    </p>
                )}

                {clinics.data.length === 0 ? (
                    <p className="rounded-lg border p-8 text-center text-muted-foreground">
                        {t('No clinics found.')}
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground">
                                <tr>
                                    {sortHeader('code', t('Code'))}
                                    {sortHeader('name', t('Name'))}
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Facility type')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Ownership')}
                                    </th>
                                    {sortHeader('status', t('Status'))}
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Default language')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Actions')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {clinics.data.map((clinic) => (
                                    <tr
                                        key={clinic.id}
                                        className="border-t align-top"
                                    >
                                        <td
                                            className="px-3 py-2 font-mono"
                                            dir="ltr"
                                        >
                                            {clinic.code}
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>
                                                {clinic.localized_name ??
                                                    clinic.name}
                                            </bdi>
                                            {clinic.short_name && (
                                                <span className="block text-muted-foreground">
                                                    <bdi>
                                                        {clinic.short_name}
                                                    </bdi>
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            {label(
                                                facilityTypeOptions,
                                                clinic.facility_type,
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            {label(
                                                ownershipTypeOptions,
                                                clinic.ownership_type,
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            {statusBadge(clinic.status)}
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>
                                                {languageName(
                                                    clinic.default_locale_code,
                                                )}
                                            </bdi>
                                        </td>
                                        <td className="px-3 py-2">
                                            {actions(clinic)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                    <p className="text-muted-foreground" aria-live="polite">
                        {clinics.total > 0 &&
                            t('Showing :from–:to of :total', {
                                from: clinics.from ?? 0,
                                to: clinics.to ?? 0,
                                total: clinics.total,
                            })}
                    </p>
                    <nav
                        aria-label={t('Pagination')}
                        className="flex flex-wrap items-center gap-2"
                    >
                        <Select
                            value={String(filters.per_page)}
                            onValueChange={(value) =>
                                visit({ per_page: Number(value) })
                            }
                        >
                            <SelectTrigger
                                size="sm"
                                className="w-20"
                                aria-label={t('Rows per page')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {PER_PAGE.map((size) => (
                                    <SelectItem key={size} value={String(size)}>
                                        {size}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <PageLink
                            href={clinics.prev_page_url}
                            label={t('Previous')}
                        />
                        <span className="text-muted-foreground">
                            {t('Page :current of :last', {
                                current: clinics.current_page,
                                last: clinics.last_page,
                            })}
                        </span>
                        <PageLink
                            href={clinics.next_page_url}
                            label={t('Next')}
                        />
                    </nav>
                </div>
            </div>

            {(canCreate || canUpdate) && (
                <>
                    <ClinicFormDialog
                        key={creating ? 'create-open' : 'create-closed'}
                        facilityTypeOptions={facilityTypeOptions}
                        ownershipTypeOptions={ownershipTypeOptions}
                        languageOptions={languageOptions}
                        open={creating}
                        onOpenChange={setCreating}
                    />
                    <ClinicFormDialog
                        key={editing ? `edit-${editing.id}` : 'edit-closed'}
                        clinic={editing}
                        canChangeDefault={canManageSupportedLocales}
                        facilityTypeOptions={facilityTypeOptions}
                        ownershipTypeOptions={ownershipTypeOptions}
                        languageOptions={languageOptions}
                        open={editing !== null}
                        onOpenChange={(open) => !open && setEditing(null)}
                    />
                </>
            )}

            {translating && (
                <ClinicTranslationDialog
                    clinic={translating}
                    locales={translationLocales}
                    close={() => setTranslating(null)}
                />
            )}
            <Dialog
                open={viewing !== null}
                onOpenChange={(open) => !open && setViewing(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            <bdi>
                                {viewing?.localized_name ?? viewing?.name}
                            </bdi>
                        </DialogTitle>
                        <DialogDescription>
                            <bdi dir="ltr">{viewing?.code}</bdi>
                        </DialogDescription>
                    </DialogHeader>
                    {viewing && (
                        <dl className="grid grid-cols-2 gap-2 text-sm">
                            <dt>{t('Short name')}</dt>
                            <dd>
                                <bdi>{viewing.short_name ?? '—'}</bdi>
                            </dd>
                            <dt>{t('Facility type')}</dt>
                            <dd>
                                {label(
                                    facilityTypeOptions,
                                    viewing.facility_type,
                                )}
                            </dd>
                            <dt>{t('Ownership')}</dt>
                            <dd>
                                {label(
                                    ownershipTypeOptions,
                                    viewing.ownership_type,
                                )}
                            </dd>
                            <dt>{t('Status')}</dt>
                            <dd>{statusBadge(viewing.status)}</dd>
                            <dt>{t('Default language')}</dt>
                            <dd>
                                <bdi>
                                    {languageName(viewing.default_locale_code)}
                                </bdi>
                            </dd>
                            <dt>{t('Created')}</dt>
                            <dd dir="ltr">
                                {viewing.created_at?.slice(0, 10) ?? '—'}
                            </dd>
                            {viewing.public_description && (
                                <>
                                    <dt>{t('Public description')}</dt>
                                    <dd
                                        className="break-words whitespace-pre-wrap"
                                        dir="auto"
                                    >
                                        {viewing.public_description}
                                    </dd>
                                </>
                            )}
                        </dl>
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={statusChange !== null}
                onOpenChange={(open) =>
                    !open && !changing && setStatusChange(null)
                }
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {statusChange &&
                                t(ACTION_LABEL[statusChange.action])}
                        </DialogTitle>
                        <DialogDescription>
                            {statusChange?.action === 'close'
                                ? t(
                                      'Closing is final: a closed clinic cannot be reopened or edited.',
                                  )
                                : t('Change the status of :code?', {
                                      code: statusChange?.clinic.code ?? '',
                                  })}
                        </DialogDescription>
                    </DialogHeader>
                    <InputError message={statusError} />
                    <DialogFooter>
                        <Button
                            variant="outline"
                            disabled={changing}
                            onClick={() => setStatusChange(null)}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button
                            variant={
                                statusChange?.action === 'close'
                                    ? 'destructive'
                                    : 'default'
                            }
                            disabled={changing}
                            onClick={confirmStatus}
                        >
                            {t('Confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

function PageLink({ href, label }: { href: string | null; label: string }) {
    if (!href) {
        return (
            <Button variant="outline" size="sm" disabled>
                {label}
            </Button>
        );
    }

    return (
        <Button variant="outline" size="sm" asChild>
            <Link href={href} preserveScroll preserveState>
                {label}
            </Link>
        </Button>
    );
}

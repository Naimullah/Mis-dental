import { Head, Link, router, setLayoutProps } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowLeft,
    ArrowUp,
    ArrowUpDown,
    Pencil,
    Plus,
    Star,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { BranchFormDialog } from '@/components/clinics/branch-form-dialog';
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
    BranchClinic,
    BranchFilters,
    BranchLegalEntity,
    BranchRow,
    BranchStatus,
    CodeName,
} from '@/types/branch';
import type { Option } from '@/types/clinic';
import type { Paginated } from '@/types/currency';

type Props = {
    clinic: BranchClinic;
    branches: Paginated<BranchRow>;
    filters: BranchFilters;
    statusOptions: Option[];
    /** Not named `locales`: that shared prop feeds the interface language switcher. */
    languageOptions: CodeName[];
    countryOptions: CodeName[];
    currencyOptions: CodeName[];
    timeZoneOptions: string[];
    legalEntityOptions?: BranchLegalEntity[];
    canManage: boolean;
    canViewAddresses?: boolean;
    canViewContacts?: boolean;
    canViewLicenses?: boolean;
    canViewSupportedLocales?: boolean;
    canManageSupportedLocales?: boolean;
    canViewSettings?: boolean;
    canViewTranslations?: boolean;
    hasEligibleMembershipBranches?: boolean;
    canViewMemberships?: boolean;
    canViewClosures?: boolean;
    canViewWorkingHours?: boolean;
};

const PER_PAGE = [10, 25, 50, 100];
const CLINICS_URL = '/platform/tenants/clinics';

const STATUS_ACTION: Record<BranchStatus, string> = {
    draft: 'Reset to draft',
    active: 'Activate',
    suspended: 'Suspend',
    closed: 'Close branch',
};

export default function BranchesIndex({
    clinic,
    branches,
    filters,
    statusOptions,
    languageOptions,
    countryOptions,
    currencyOptions,
    timeZoneOptions,
    legalEntityOptions = [],
    canManage,
    canViewAddresses = false,
    canViewContacts = false,
    canViewLicenses = false,
    canViewSupportedLocales = false,
    canManageSupportedLocales = false,
    canViewSettings = false,
    canViewTranslations = false,
    hasEligibleMembershipBranches = true,
    canViewMemberships = false,
    canViewClosures = false,
    canViewWorkingHours = false,
}: Props) {
    const { t } = useTrans();
    const url = `${CLINICS_URL}/${clinic.id}/branches`;
    const [search, setSearch] = useState(filters.q);
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<BranchRow | null>(null);
    const [statusChange, setStatusChange] = useState<{
        branch: BranchRow;
        status: BranchStatus;
    } | null>(null);
    const [statusError, setStatusError] = useState('');
    const [changing, setChanging] = useState(false);
    const [mainError, setMainError] = useState('');
    const [makingMain, setMakingMain] = useState(false);
    const clinicClosed = clinic.status === 'closed';

    useEffect(() => {
        setLayoutProps({
            breadcrumbs: [
                { title: t('Tenants'), href: CLINICS_URL },
                { title: t('Clinics'), href: CLINICS_URL },
                { title: t('Branches'), href: url },
            ],
        });
    }, [t, url]);

    const visit = (changes: Partial<BranchFilters>) =>
        router.get(
            url,
            { ...filters, ...changes },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    useEffect(() => {
        if (search.trim() === filters.q) {
            return;
        }

        const timer = window.setTimeout(() => visit({ q: search.trim() }), 300);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const nameOf = (options: CodeName[], code: string | null) =>
        code === null
            ? '—'
            : (options.find((option) => option.code === code)?.name ?? code);
    const statusLabel = (status: string) =>
        statusOptions.find((option) => option.value === status)?.label ??
        status;

    const sortHeader = (column: BranchFilters['sort'], text: string) => {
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
            `${url}/${statusChange.branch.id}/status`,
            { status: statusChange.status },
            {
                preserveScroll: true,
                onSuccess: () => setStatusChange(null),
                onError: (errors) =>
                    setStatusError(Object.values(errors).join(' ')),
                onFinish: () => setChanging(false),
            },
        );
    };

    const makeMain = (branch: BranchRow) => {
        setMakingMain(true);
        setMainError('');
        router.patch(
            `${url}/${branch.id}/main`,
            {},
            {
                preserveScroll: true,
                onError: (errors) =>
                    setMainError(Object.values(errors).join(' ')),
                onFinish: () => setMakingMain(false),
            },
        );
    };

    const actions = (branch: BranchRow) => (
        <div className="flex flex-wrap gap-2">
            {branch.status !== 'closed' && (
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setEditing(branch)}
                >
                    <Pencil aria-hidden />
                    {t('Edit')}
                </Button>
            )}
            {branch.status === 'active' &&
                !branch.is_main_branch &&
                branch.legal_entity_id && (
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={makingMain}
                        onClick={() => makeMain(branch)}
                    >
                        <Star aria-hidden />
                        {t('Make main branch')}
                    </Button>
                )}
            {branch.allowed_statuses.map((status) => (
                <Button
                    key={status}
                    variant={status === 'closed' ? 'ghost' : 'outline'}
                    size="sm"
                    disabled={status === 'active' && !branch.legal_entity_id}
                    title={
                        status === 'active' && !branch.legal_entity_id
                            ? t(
                                  'Assign a registered legal entity from this clinic first.',
                              )
                            : undefined
                    }
                    onClick={() => {
                        setStatusError('');
                        setStatusChange({ branch, status });
                    }}
                >
                    {t(STATUS_ACTION[status])}
                </Button>
            ))}
        </div>
    );

    return (
        <>
            <Head title={t('Branches')} />

            <div className="module-index">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex flex-col gap-2">
                        <Button
                            variant="ghost"
                            size="sm"
                            className="w-fit"
                            asChild
                        >
                            <Link href={CLINICS_URL}>
                                <ArrowLeft
                                    className="rtl:rotate-180"
                                    aria-hidden
                                />
                                {t('Back to clinics')}
                            </Link>
                        </Button>
                        <Heading
                            title={t('Branches')}
                            description={t(
                                'Branches of :name. A clinic needs an active main branch before it can be activated.',
                                { name: clinic.name },
                            )}
                        />
                        <p className="text-sm text-muted-foreground">
                            <bdi dir="ltr" className="font-mono">
                                {clinic.code}
                            </bdi>
                        </p>
                    </div>
                    {canManage && !clinicClosed && (
                        <Button onClick={() => setCreating(true)}>
                            <Plus aria-hidden />
                            {t('Add branch')}
                        </Button>
                    )}
                </div>

                {canViewMemberships &&
                    !clinicClosed &&
                    !hasEligibleMembershipBranches && (
                        <div className="flex flex-wrap items-center gap-3 rounded-md border p-3">
                            <p>
                                {t(
                                    'An open branch is required before you can assign memberships.',
                                )}
                            </p>
                            {canManage && (
                                <Button
                                    variant="outline"
                                    onClick={() => setCreating(true)}
                                >
                                    {t('Add branch')}
                                </Button>
                            )}
                        </div>
                    )}
                {clinicClosed && (
                    <p className="rounded-lg border p-3 text-sm text-muted-foreground">
                        {t(
                            'This clinic is closed, so its branches can no longer be changed.',
                        )}
                    </p>
                )}

                <div className="module-filters flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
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
                    <Select
                        value={filters.status}
                        onValueChange={(value) =>
                            visit({ status: value as BranchFilters['status'] })
                        }
                    >
                        <SelectTrigger
                            className="sm:w-44"
                            aria-label={t('Status')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('All statuses')}
                            </SelectItem>
                            {statusOptions.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <InputError role="alert" message={mainError} />

                {branches.data.length === 0 ? (
                    <p className="rounded-lg border p-8 text-center text-muted-foreground">
                        {t('No branches found.')}
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground">
                                <tr>
                                    {sortHeader('code', t('Code'))}
                                    {sortHeader('name', t('Name'))}
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Legal entity')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Country')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Time zone')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Currency')}
                                    </th>
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Default language')}
                                    </th>
                                    {sortHeader('status', t('Status'))}
                                    {canManage && !clinicClosed && (
                                        <th className="px-3 py-2 text-start font-medium">
                                            {t('Actions')}
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {branches.data.map((branch) => (
                                    <tr
                                        key={branch.id}
                                        className="border-t align-top"
                                    >
                                        <td
                                            className="px-3 py-2 font-mono"
                                            dir="ltr"
                                        >
                                            {branch.code}
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>
                                                {branch.localized_name ??
                                                    branch.name}
                                            </bdi>
                                            {branch.public_description && (
                                                <p
                                                    dir="auto"
                                                    className="max-w-sm text-sm break-words whitespace-pre-wrap text-muted-foreground"
                                                >
                                                    {branch.public_description}
                                                </p>
                                            )}
                                            {canViewLicenses && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/licenses`}
                                                >
                                                    {t('Branch licenses')}
                                                </Link>
                                            )}
                                            {canViewSupportedLocales && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/supported-locales`}
                                                >
                                                    {t('Branch languages')}
                                                </Link>
                                            )}
                                            {canViewSettings && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/settings`}
                                                >
                                                    {t('Branch settings')}
                                                </Link>
                                            )}
                                            {canViewTranslations && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/translations`}
                                                >
                                                    {t('Branch translations')}
                                                </Link>
                                            )}
                                            {canViewMemberships && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/memberships`}
                                                >
                                                    {t('Branch memberships')}
                                                </Link>
                                            )}
                                            {canViewClosures && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/closures`}
                                                >
                                                    {t('Branch closures')}
                                                </Link>
                                            )}
                                            {canViewWorkingHours && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/working-hours`}
                                                >
                                                    {t('Branch working hours')}
                                                </Link>
                                            )}
                                            {canViewContacts && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/contacts`}
                                                >
                                                    {t('Branch contacts')}
                                                </Link>
                                            )}
                                            {canViewAddresses && (
                                                <Link
                                                    className="block text-sm underline underline-offset-2"
                                                    href={`${url}/${branch.id}/addresses`}
                                                >
                                                    {t('Branch addresses')}
                                                </Link>
                                            )}
                                            {branch.is_main_branch && (
                                                <Badge
                                                    className="ms-2"
                                                    variant="outline"
                                                >
                                                    {t('Main branch')}
                                                </Badge>
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>
                                                {branch.legal_entity_name ??
                                                    t(
                                                        branch.status ===
                                                            'active'
                                                            ? 'Legal entity assignment required'
                                                            : 'Not set',
                                                    )}
                                            </bdi>
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>
                                                {nameOf(
                                                    countryOptions,
                                                    branch.country_iso2,
                                                )}
                                            </bdi>
                                        </td>
                                        <td className="px-3 py-2" dir="ltr">
                                            {branch.time_zone ?? '—'}
                                        </td>
                                        <td className="px-3 py-2" dir="ltr">
                                            {branch.currency_code ?? '—'}
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>
                                                {nameOf(
                                                    languageOptions,
                                                    branch.default_locale_code,
                                                )}
                                            </bdi>
                                        </td>
                                        <td className="px-3 py-2">
                                            <Badge
                                                variant={
                                                    branch.status === 'active'
                                                        ? 'default'
                                                        : branch.status ===
                                                            'closed'
                                                          ? 'secondary'
                                                          : 'outline'
                                                }
                                            >
                                                {statusLabel(branch.status)}
                                            </Badge>
                                        </td>
                                        {canManage && !clinicClosed && (
                                            <td className="px-3 py-2">
                                                {actions(branch)}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="module-pagination flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                    <p className="text-muted-foreground" aria-live="polite">
                        {branches.total > 0 &&
                            t('Showing :from–:to of :total', {
                                from: branches.from ?? 0,
                                to: branches.to ?? 0,
                                total: branches.total,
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
                            href={branches.prev_page_url}
                            label={t('Previous')}
                        />
                        <span className="text-muted-foreground">
                            {t('Page :current of :last', {
                                current: branches.current_page,
                                last: branches.last_page,
                            })}
                        </span>
                        <PageLink
                            href={branches.next_page_url}
                            label={t('Next')}
                        />
                    </nav>
                </div>
            </div>

            {canManage && !clinicClosed && (
                <>
                    <BranchFormDialog
                        key={creating ? 'create-open' : 'create-closed'}
                        clinicId={clinic.id}
                        countryOptions={countryOptions}
                        currencyOptions={currencyOptions}
                        languageOptions={languageOptions}
                        timeZoneOptions={timeZoneOptions}
                        legalEntityOptions={legalEntityOptions}
                        open={creating}
                        onOpenChange={setCreating}
                    />
                    <BranchFormDialog
                        key={editing ? `edit-${editing.id}` : 'edit-closed'}
                        clinicId={clinic.id}
                        branch={editing}
                        canChangeDefault={canManageSupportedLocales}
                        countryOptions={countryOptions}
                        currencyOptions={currencyOptions}
                        languageOptions={languageOptions}
                        timeZoneOptions={timeZoneOptions}
                        legalEntityOptions={legalEntityOptions}
                        open={editing !== null}
                        onOpenChange={(open) => !open && setEditing(null)}
                    />
                </>
            )}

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
                                t(STATUS_ACTION[statusChange.status])}
                        </DialogTitle>
                        <DialogDescription>
                            {statusChange?.status === 'closed'
                                ? t(
                                      'Closing is final: a closed branch cannot be reopened or edited.',
                                  )
                                : t('Change the status of :code?', {
                                      code: statusChange?.branch.code ?? '',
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
                                statusChange?.status === 'closed'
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

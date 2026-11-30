import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Action =
    | 'enable'
    | 'disable'
    | 'set_default'
    | 'inherit'
    | 'inherit_default';
type Filters = {
    q: string | null;
    state: string;
    sort: string;
    direction: string;
};
type LocaleRow = {
    code: string;
    name: string;
    is_active: boolean;
    is_enabled: boolean | null;
    is_default: boolean;
    clinic_enabled?: boolean;
    override_enabled?: boolean | null;
};

const states = {
    all: 'All languages',
    enabled: 'Enabled',
    disabled: 'Disabled',
    available: 'Available languages',
    default: 'Default',
};

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

export default function ClinicSupportedLocales({
    clinic,
    branch,
    branchSupportedLocalesUrl,
    clinicSupportedLocalesUrl,
    canInheritDefault = false,
    clinicLocales,
    filters,
    canManage,
}: {
    clinic: { id: number; name: string; default_locale_code: string };
    branch?: { id: number; name: string; default_locale_code: string | null };
    branchSupportedLocalesUrl?: string;
    clinicSupportedLocalesUrl?: string;
    canInheritDefault?: boolean;
    clinicLocales: {
        data: LocaleRow[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: Filters;
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const url = branchSupportedLocalesUrl ?? clinicSupportedLocalesUrl ?? '';
    const title = t(branch ? 'Branch languages' : 'Supported languages');
    const defaultCode =
        branch?.default_locale_code ?? clinic.default_locale_code;
    const [query, setQuery] = useState(filters);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    function filter(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        router.get(url, query);
    }

    function change(code: string, action: Action) {
        setBusy(true);
        setError('');
        setMessage('');
        router.put(
            url + '/' + encodeURIComponent(code),
            { action },
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors).join(' ')),
                onSuccess: () => setMessage(t('Saved.')),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={title} />
            <Heading
                title={title}
                description={
                    branch ? clinic.name + ' / ' + branch.name : clinic.name
                }
            />
            <p>
                {t('Default language')} <bdi>{defaultCode}</bdi>
                {branch && !branch.default_locale_code && (
                    <span> · {t('Inherited from clinic')}</span>
                )}
            </p>
            <form onSubmit={filter} className="flex flex-wrap items-end gap-3">
                <label className="space-y-1">
                    <span className="block text-sm">{t('Search')}</span>
                    <Input
                        value={query.q ?? ''}
                        maxLength={100}
                        onChange={(event) =>
                            setQuery({ ...query, q: event.target.value })
                        }
                    />
                </label>
                <label className="space-y-1">
                    <span className="block text-sm">{t('Status')}</span>
                    <select
                        className={selectStyle}
                        value={query.state}
                        onChange={(event) =>
                            setQuery({ ...query, state: event.target.value })
                        }
                    >
                        {Object.entries(states).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="space-y-1">
                    <span className="block text-sm">{t('Sort by')}</span>
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="code">{t('Code')}</option>
                        <option value="name">{t('English name')}</option>
                    </select>
                </label>
                <label className="space-y-1">
                    <span className="block text-sm">{t('Sort order')}</span>
                    <select
                        className={selectStyle}
                        value={query.direction}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                direction: event.target.value,
                            })
                        }
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <Button variant="outline">{t('Apply filters')}</Button>
            </form>
            <InputError message={error} />
            {message && <p role="status">{message}</p>}
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-start text-sm">
                    <thead>
                        <tr className="border-b">
                            <th className="p-3 text-start" scope="col">
                                {t('Language')}
                            </th>
                            <th className="p-3 text-start" scope="col">
                                {t('Status')}
                            </th>
                            {canManage && (
                                <th className="p-3 text-start" scope="col">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {clinicLocales.data.map((locale) => (
                            <tr
                                key={locale.code}
                                className="border-b last:border-b-0"
                            >
                                <th
                                    className="p-3 text-start font-medium"
                                    scope="row"
                                >
                                    <bdi>{locale.name}</bdi>{' '}
                                    <bdi className="text-muted-foreground">
                                        {locale.code}
                                    </bdi>
                                </th>
                                <td className="p-3">
                                    {locale.is_default
                                        ? t('Default')
                                        : locale.is_enabled
                                          ? t('Enabled')
                                          : locale.is_enabled === false
                                            ? t('Disabled')
                                            : t('Available')}
                                    {branch && (
                                        <span className="block text-muted-foreground">
                                            {t(
                                                locale.override_enabled === null
                                                    ? 'Inherited from clinic'
                                                    : 'Branch override',
                                            )}
                                            {locale.clinic_enabled === false &&
                                                ' · ' + t('Disabled at clinic')}
                                        </span>
                                    )}
                                    {!locale.is_active && (
                                        <span className="block text-muted-foreground">
                                            {t('Disabled globally')}
                                        </span>
                                    )}
                                </td>
                                {canManage && (
                                    <td className="flex flex-wrap gap-2 p-3">
                                        {branch &&
                                            locale.override_enabled !== null &&
                                            branch.default_locale_code !==
                                                locale.code && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        change(
                                                            locale.code,
                                                            'inherit',
                                                        )
                                                    }
                                                >
                                                    {t('Reset to inheritance')}
                                                </Button>
                                            )}
                                        {branch &&
                                            canInheritDefault &&
                                            branch.default_locale_code ===
                                                locale.code && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        change(
                                                            locale.code,
                                                            'inherit_default',
                                                        )
                                                    }
                                                >
                                                    {t(
                                                        'Inherit clinic default',
                                                    )}
                                                </Button>
                                            )}
                                        {locale.is_enabled &&
                                            !locale.is_default && (
                                                <>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={
                                                            busy ||
                                                            !locale.is_active
                                                        }
                                                        onClick={() =>
                                                            change(
                                                                locale.code,
                                                                'set_default',
                                                            )
                                                        }
                                                    >
                                                        {t('Set as default')}
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            change(
                                                                locale.code,
                                                                'disable',
                                                            )
                                                        }
                                                    >
                                                        {t('Disable')}
                                                    </Button>
                                                </>
                                            )}
                                        {!locale.is_enabled &&
                                            locale.clinic_enabled !== false &&
                                            locale.is_active && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        change(
                                                            locale.code,
                                                            'enable',
                                                        )
                                                    }
                                                >
                                                    {t('Enable')}
                                                </Button>
                                            )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {clinicLocales.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 3 : 2} className="p-3">
                                    {t('No languages found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {clinicLocales.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {clinicLocales.prev_page_url && (
                        <Button asChild variant="outline">
                            <Link href={clinicLocales.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {clinicLocales.current_page} / {clinicLocales.last_page}
                    </bdi>
                    {clinicLocales.next_page_url && (
                        <Button asChild variant="outline">
                            <Link href={clinicLocales.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}

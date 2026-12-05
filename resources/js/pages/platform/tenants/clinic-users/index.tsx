import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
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
import { useTrans } from '@/lib/i18n';

const url = '/platform/tenants/clinic-users';
const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

type Account = {
    id: number;
    username: string;
    name: string;
    email: string;
    locale_code: string | null;
    is_active: boolean | number;
    clinic_name: string | null;
    email_locked?: boolean;
};
type Filters = {
    q: string | null;
    status: string | null;
    sort: string;
    direction: string;
};
const blank = {
    username: '',
    name: '',
    email: '',
    locale_code: '',
    password: '',
    password_confirmation: '',
};

export default function ClinicUsers({
    filters,
    accounts,
    languageOptions,
    canManage,
}: {
    filters: Filters;
    accounts: {
        data: Account[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    languageOptions: {
        code: string;
        native_name?: string | null;
        english_name: string;
    }[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Account | null>(null);
    const [loading, setLoading] = useState(false);
    const [statusTarget, setStatusTarget] = useState<Account | null>(null);
    const [changing, setChanging] = useState(false);
    const form = useForm(blank);
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const formErrors: Record<string, string | undefined> = form.errors;

    function edit(account: Account | null) {
        setEditing(account);
        form.clearErrors();
        form.setData(
            account
                ? {
                      ...blank,
                      username: account.username,
                      name: account.name,
                      email: account.email,
                      locale_code: account.locale_code ?? '',
                  }
                : blank,
        );
    }

    const fields = [
        ['username', 'Username', 'text'],
        ['name', 'Name', 'text'],
        ['email', 'Email address', 'email'],
        ...(editing
            ? []
            : [
                  ['password', 'Password', 'password'],
                  ['password_confirmation', 'Confirm password', 'password'],
              ]),
    ] as [keyof typeof blank, string, string][];

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Clinic users')} />
            <Heading title={t('Clinic users')} />
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query, {
                        onStart: () => setLoading(true),
                        onFinish: () => setLoading(false),
                    });
                }}
            >
                <label>
                    {t('Search')}
                    <Input
                        maxLength={120}
                        value={query.q ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, q: event.target.value })
                        }
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        className={selectStyle}
                        value={query.status ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, status: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="name">{t('Name')}</option>
                        <option value="username">{t('Username')}</option>
                        <option value="email">{t('Email address')}</option>
                        <option value="is_active">{t('Status')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort order')}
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
            {canManage && (
                <form
                    id="account-editor"
                    className="grid max-w-3xl gap-3 rounded-md border p-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        if (editing) {
                            form.transform(
                                ({ username, name, email, locale_code }) => ({
                                    username,
                                    name,
                                    email,
                                    locale_code: locale_code || null,
                                }),
                            );
                            form.put(`${url}/${editing.id}`, options);
                        } else {
                            form.transform((data) => ({
                                ...data,
                                locale_code: data.locale_code || null,
                            }));
                            form.post(url, options);
                        }
                    }}
                >
                    <h2 className="font-medium md:col-span-2">
                        {t(editing ? 'Edit clinic user' : 'Add clinic user')}
                    </h2>
                    {fields.map(([field, label, type]) => (
                        <label key={field} className="grid gap-1">
                            {t(label)}
                            <Input
                                required
                                type={type}
                                dir={field === 'name' ? 'auto' : 'ltr'}
                                autoComplete={
                                    type === 'password' ? 'new-password' : 'off'
                                }
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(field, event.target.value)
                                }
                                readOnly={
                                    field === 'email' && editing?.email_locked
                                }
                            />
                            {field === 'email' && editing?.email_locked && (
                                <span className="text-sm text-muted-foreground">
                                    {t(
                                        'Only the platform owner or the account holder can change the email of a privileged account.',
                                    )}
                                </span>
                            )}
                            <InputError message={formErrors[field]} />
                        </label>
                    ))}
                    <label className="grid gap-1">
                        {t('Default language')}
                        <select
                            className={selectStyle}
                            value={form.data.locale_code}
                            onChange={(event) =>
                                form.setData('locale_code', event.target.value)
                            }
                        >
                            <option value="">—</option>
                            {languageOptions.map((language) => (
                                <option
                                    key={language.code}
                                    value={language.code}
                                >
                                    {language.native_name ||
                                        language.english_name}
                                </option>
                            ))}
                            {editing?.locale_code &&
                                !languageOptions.some(
                                    ({ code }) => code === editing.locale_code,
                                ) && (
                                    <option value={editing.locale_code}>
                                        {editing.locale_code}
                                    </option>
                                )}
                        </select>
                        <InputError message={formErrors.locale_code} />
                    </label>
                    <div className="flex gap-2 md:col-span-2">
                        <Button disabled={form.processing}>{t('Save')}</Button>
                        {editing && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => edit(null)}
                            >
                                {t('Cancel')}
                            </Button>
                        )}
                    </div>
                </form>
            )}
            <InputError message={errors.is_active} />
            {loading && (
                <p role="status" className="text-sm text-muted-foreground">
                    {t('Loading…')}
                </p>
            )}
            <div
                className="overflow-x-auto rounded-md border"
                aria-busy={loading}
            >
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                'Name',
                                'Username',
                                'Email address',
                                'Clinic',
                                'Status',
                            ]
                                .concat(canManage ? ['Actions'] : [])
                                .map((label) => (
                                    <th
                                        key={label}
                                        scope="col"
                                        className="p-3 text-start"
                                    >
                                        {t(label)}
                                    </th>
                                ))}
                        </tr>
                    </thead>
                    <tbody>
                        {accounts.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>{row.name}</bdi>
                                </th>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.username}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.email}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>
                                        {row.clinic_name ??
                                            t('Not assigned to a clinic yet')}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(row.is_active ? 'Active' : 'Inactive')}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <a
                                                    href="#account-editor"
                                                    onClick={() => edit(row)}
                                                >
                                                    {t('Edit')}
                                                </a>
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setStatusTarget(row)
                                                }
                                            >
                                                {t(
                                                    row.is_active
                                                        ? 'Deactivate'
                                                        : 'Reactivate',
                                                )}
                                            </Button>
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {accounts.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 6 : 5} className="p-3">
                                    {t('No clinic users found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {accounts.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {accounts.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={accounts.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {accounts.current_page} / {accounts.last_page}
                    </bdi>
                    {accounts.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={accounts.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
            {statusTarget && (
                <Dialog
                    open
                    onOpenChange={(open) =>
                        !open && !changing && setStatusTarget(null)
                    }
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                {t(
                                    statusTarget.is_active
                                        ? 'Deactivate'
                                        : 'Reactivate',
                                )}
                            </DialogTitle>
                            <DialogDescription>
                                <bdi>{statusTarget.name}</bdi>
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter>
                            <Button
                                variant="outline"
                                disabled={changing}
                                onClick={() => setStatusTarget(null)}
                            >
                                {t('Cancel')}
                            </Button>
                            <Button
                                disabled={changing}
                                onClick={() =>
                                    router.patch(
                                        `${url}/${statusTarget.id}/status`,
                                        { is_active: !statusTarget.is_active },
                                        {
                                            preserveScroll: true,
                                            onStart: () => setChanging(true),
                                            onFinish: () => {
                                                setChanging(false);
                                                setStatusTarget(null);
                                            },
                                        },
                                    )
                                }
                            >
                                {t('Confirm')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            )}
        </section>
    );
}

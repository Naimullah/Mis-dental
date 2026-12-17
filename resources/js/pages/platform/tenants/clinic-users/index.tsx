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
    branch_code: string | null;
    membership_status: string | null;
    system_role: string | null;
    last_login_at: string | null;
    memberships: {
        membership_id: number;
        membership_status: string;
        is_primary: boolean | number;
        clinic_code: string | null;
        clinic_name: string | null;
        branch_code: string | null;
        role: string | null;
        roles?: string[];
        memberships_url?: string | null;
        roles_url?: string | null;
    }[];
    email_locked?: boolean;
};
type Filters = {
    q: string | null;
    status: string | null;
    clinic_id: number | null;
    branch_id: number | null;
    role: string | null;
    sort: string;
    direction: string;
};
type ClinicOption = { id: number; code: string; name: string };
type BranchOption = {
    id: number;
    clinic_id?: number;
    code: string;
    clinic_name: string;
};
type RoleOption = { code: string; name: string };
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
    clinicOptions,
    branchOptions,
    roleOptions,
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
    clinicOptions: ClinicOption[];
    branchOptions: BranchOption[];
    roleOptions: RoleOption[];
}) {
    const { t, direction, locale } = useTrans();
    const [query, setQuery] = useState(filters);
    const [selected, setSelected] = useState<Account | null>(null);
    const [editing, setEditing] = useState<Account | null>(null);
    const [loading, setLoading] = useState(false);
    const [statusTarget, setStatusTarget] = useState<Account | null>(null);
    const [changing, setChanging] = useState(false);
    const form = useForm(blank);
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const formErrors: Record<string, string | undefined> = form.errors;
    const date = (value: string | null) =>
        value
            ? new Intl.DateTimeFormat(locale, {
                  dateStyle: 'medium',
                  timeStyle: 'short',
              }).format(new Date(value))
            : t('Never');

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
        ['password', 'Password', 'password'],
        ['password_confirmation', 'Confirm password', 'password'],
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
                        type="search"
                        dir="auto"
                        placeholder={t('Search by username, name, or email')}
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
                    {t('Clinic')}
                    <select
                        className={selectStyle}
                        value={query.clinic_id ?? ''}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                branch_id: null,
                                clinic_id: event.target.value
                                    ? Number(event.target.value)
                                    : null,
                            })
                        }
                    >
                        <option value="">{t('All clinics')}</option>
                        {clinicOptions.map((clinic) => (
                            <option key={clinic.id} value={clinic.id}>
                                {clinic.code} — {clinic.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Branch')}
                    <select
                        className={selectStyle}
                        value={query.branch_id ?? ''}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                branch_id: event.target.value
                                    ? Number(event.target.value)
                                    : null,
                            })
                        }
                    >
                        <option value="">{t('All branches')}</option>
                        {branchOptions
                            .filter(
                                (branch) =>
                                    !query.clinic_id ||
                                    Number(query.clinic_id) ===
                                        branch.clinic_id,
                            )
                            .map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.clinic_name} — {branch.code}
                                </option>
                            ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('System role')}
                    <select
                        className={selectStyle}
                        value={query.role ?? ''}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                role: event.target.value || null,
                            })
                        }
                    >
                        <option value="">{t('All roles')}</option>
                        {roleOptions.map((role) => (
                            <option key={role.code} value={role.code}>
                                {role.code}
                            </option>
                        ))}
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
                {(query.q ||
                    query.status ||
                    query.clinic_id ||
                    query.branch_id ||
                    query.role) && (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => {
                            router.get(
                                url,
                                {
                                    q: null,
                                    status: null,
                                    clinic_id: null,
                                    branch_id: null,
                                    role: null,
                                    sort: 'name',
                                    direction: 'asc',
                                },
                                { preserveScroll: true },
                            );
                            setQuery({
                                q: null,
                                status: null,
                                clinic_id: null,
                                branch_id: null,
                                role: null,
                                sort: 'name',
                                direction: 'asc',
                            });
                        }}
                    >
                        {t('Clear filters')}
                    </Button>
                )}
            </form>
            {[
                'q',
                'status',
                'clinic_id',
                'branch_id',
                'role',
                'sort',
                'direction',
            ].map((filter) => (
                <InputError key={filter} message={errors[filter]} />
            ))}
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
                                ({
                                    username,
                                    name,
                                    email,
                                    locale_code,
                                    password,
                                    password_confirmation,
                                }) => ({
                                    username,
                                    name,
                                    email,
                                    locale_code: locale_code || null,
                                    ...(password
                                        ? { password, password_confirmation }
                                        : {}),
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
                                required={
                                    !editing ||
                                    (field !== 'password' &&
                                        field !== 'password_confirmation')
                                }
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
                                'Branch',
                                'System role',
                                'Status',
                                'Membership status',
                                'Last login',
                                'Actions',
                            ].map((label) => (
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
                                        {row.memberships?.length
                                            ? row.memberships
                                                  .map(
                                                      (membership) =>
                                                          membership.clinic_name ??
                                                          membership.clinic_code ??
                                                          t('Unknown clinic'),
                                                  )
                                                  .filter(
                                                      (value, index, values) =>
                                                          values.indexOf(
                                                              value,
                                                          ) === index,
                                                  )
                                                  .join(', ')
                                            : (row.clinic_name ??
                                              t(
                                                  'Not assigned to a clinic yet',
                                              ))}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {row.memberships.length
                                        ? row.memberships.map((membership) => (
                                              <div
                                                  key={membership.membership_id}
                                              >
                                                  {membership.memberships_url ? (
                                                      <Link
                                                          className="underline"
                                                          href={
                                                              membership.memberships_url
                                                          }
                                                      >
                                                          <bdi>
                                                              {membership.branch_code ??
                                                                  t(
                                                                      'Unknown branch',
                                                                  )}
                                                          </bdi>
                                                      </Link>
                                                  ) : (
                                                      <bdi>
                                                          {membership.branch_code ??
                                                              t(
                                                                  'Unknown branch',
                                                              )}
                                                      </bdi>
                                                  )}
                                              </div>
                                          ))
                                        : t('None')}
                                </td>
                                <td className="p-3">
                                    {row.memberships.length
                                        ? row.memberships.map((membership) => {
                                              const roles =
                                                  membership.roles?.join(
                                                      ', ',
                                                  ) ||
                                                  membership.role ||
                                                  t('None');

                                              return (
                                                  <div
                                                      key={
                                                          membership.membership_id
                                                      }
                                                  >
                                                      {membership.roles_url ? (
                                                          <Link
                                                              className="underline"
                                                              href={
                                                                  membership.roles_url
                                                              }
                                                          >
                                                              <bdi>{roles}</bdi>
                                                          </Link>
                                                      ) : (
                                                          <bdi>{roles}</bdi>
                                                      )}
                                                  </div>
                                              );
                                          })
                                        : t('None')}
                                </td>
                                <td className="p-3">
                                    {t(row.is_active ? 'Active' : 'Inactive')}
                                </td>
                                <td className="p-3">
                                    {row.memberships.length
                                        ? row.memberships.map((membership) => (
                                              <div
                                                  key={membership.membership_id}
                                              >
                                                  {t(
                                                      membership.membership_status
                                                          .charAt(0)
                                                          .toUpperCase() +
                                                          membership.membership_status.slice(
                                                              1,
                                                          ),
                                                  )}
                                              </div>
                                          ))
                                        : t('None')}
                                </td>
                                <td className="p-3">
                                    {date(row.last_login_at)}
                                </td>
                                <td className="p-3">
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setSelected(row)}
                                        >
                                            {t('View')}
                                        </Button>
                                        {canManage && (
                                            <>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <Link
                                                        href={`/platform/tenants/clinic-users/${row.id}/details`}
                                                    >
                                                        {t('View')}
                                                    </Link>
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <a
                                                        href="#account-editor"
                                                        onClick={() =>
                                                            edit(row)
                                                        }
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
                                            </>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {accounts.data.length === 0 && (
                            <tr>
                                <td colSpan={10} className="p-3">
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
            <Dialog
                open={selected !== null}
                onOpenChange={(open) => !open && setSelected(null)}
            >
                <DialogContent dir={direction}>
                    <DialogHeader>
                        <DialogTitle>
                            <bdi>{selected?.name}</bdi>
                        </DialogTitle>
                        <DialogDescription>
                            <bdi dir="ltr">{selected?.email}</bdi>
                        </DialogDescription>
                    </DialogHeader>
                    {selected && (
                        <dl className="grid grid-cols-2 gap-2 text-sm">
                            <dt>{t('Username')}</dt>
                            <dd>
                                <bdi dir="ltr">{selected.username}</bdi>
                            </dd>
                            <dt>{t('Status')}</dt>
                            <dd>
                                {t(selected.is_active ? 'Active' : 'Inactive')}
                            </dd>
                            <dt>{t('Last login')}</dt>
                            <dd>{date(selected.last_login_at)}</dd>
                        </dl>
                    )}
                </DialogContent>
            </Dialog>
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

import { Head, useForm } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';

export default function ClinicUserShow({
    account,
    memberships,
    effectivePermissions,
    auditHistory,
    canManage,
}: {
    account: {
        id: number;
        username: string;
        name: string;
        email: string;
        scope: 'clinic';
        is_active: boolean;
        password_change_required: boolean;
        locale_code: string | null;
        last_login_at: string | null;
        email_verified_at: string | null;
        created_at: string | null;
        updated_at: string | null;
    };
    memberships: {
        id: number;
        clinic_id: number;
        branch_id: number;
        status: string;
        is_primary: boolean;
        starts_at: string;
        ends_at: string | null;
        branch: {
            id: number;
            clinic_id: number;
            code: string;
            name: string;
        } | null;
    }[];
    effectivePermissions: string[];
    auditHistory: {
        action: string;
        occurred_at: string;
        actor_id: number | null;
        result: string;
        scope: string;
        source: string;
        clinic_id: number | null;
    }[];
    canManage: boolean;
}) {
    const { t } = useTrans();
    const resetForm = useForm({ password: '', password_confirmation: '' });
    const date = (value: string | null) =>
        value
            ? new Intl.DateTimeFormat(undefined, {
                  dateStyle: 'medium',
                  timeStyle: 'short',
              }).format(new Date(value))
            : t('Never');

    return (
        <section dir="ltr" className="space-y-6 p-4 md:p-6">
            <Head title={account.name} />
            <Heading
                title={account.name}
                description={`@${account.username}`}
            />
            <dl className="grid gap-3 rounded-md border p-4 md:grid-cols-2">
                <div>
                    <dt className="font-medium">{t('User ID')}</dt>
                    <dd>{account.id}</dd>
                </div>
                <div>
                    <dt className="font-medium">{t('Email')}</dt>
                    <dd>{account.email}</dd>
                </div>
                <div>
                    <dt className="font-medium">{t('Status')}</dt>
                    <dd>{t(account.is_active ? 'Active' : 'Inactive')}</dd>
                </div>
                <div>
                    <dt className="font-medium">{t('Password')}</dt>
                    <dd>
                        {t(
                            account.password_change_required
                                ? 'Change required at next sign-in'
                                : 'No password change required',
                        )}
                    </dd>
                </div>
                <div>
                    <dt className="font-medium">{t('Last login')}</dt>
                    <dd>{date(account.last_login_at)}</dd>
                </div>
            </dl>
            {canManage && (
                <section className="space-y-4 rounded-md border p-4">
                    <div>
                        <h2 className="font-medium">
                            {t('Set temporary password')}
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Share this password with the user through a secure channel. It will not be displayed again.',
                            )}
                        </p>
                    </div>
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            resetForm.post(
                                `/platform/tenants/clinic-users/${account.id}/temporary-password`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => resetForm.reset(),
                                },
                            );
                        }}
                        className="space-y-4"
                    >
                        <div className="grid gap-2">
                            <Label htmlFor="temporary_password">
                                {t('Temporary password')}
                            </Label>
                            <PasswordInput
                                id="temporary_password"
                                value={resetForm.data.password}
                                onChange={(event) =>
                                    resetForm.setData(
                                        'password',
                                        event.target.value,
                                    )
                                }
                                autoComplete="new-password"
                            />
                            <InputError message={resetForm.errors.password} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="temporary_password_confirmation">
                                {t('Confirm temporary password')}
                            </Label>
                            <PasswordInput
                                id="temporary_password_confirmation"
                                value={resetForm.data.password_confirmation}
                                onChange={(event) =>
                                    resetForm.setData(
                                        'password_confirmation',
                                        event.target.value,
                                    )
                                }
                                autoComplete="new-password"
                            />
                            <InputError
                                message={resetForm.errors.password_confirmation}
                            />
                        </div>
                        <Button disabled={resetForm.processing}>
                            {t('Set temporary password')}
                        </Button>
                    </form>
                </section>
            )}
            <section className="rounded-md border p-4">
                <h2 className="font-medium">{t('Branch memberships')}</h2>
                {memberships.length === 0 ? (
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t('Not assigned to a clinic yet')}
                    </p>
                ) : (
                    <ul className="mt-2 space-y-2">
                        {memberships.map((membership) => (
                            <li key={membership.id}>
                                {membership.branch?.name ??
                                    membership.branch?.code ??
                                    t('Unknown branch')}
                                {' — '}
                                {membership.status}
                                {membership.is_primary
                                    ? ` — ${t('Primary')}`
                                    : ''}
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            <section className="rounded-md border p-4">
                <h2 className="font-medium">{t('Effective permissions')}</h2>
                {effectivePermissions.length === 0 ? (
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t('None')}
                    </p>
                ) : (
                    <ul className="mt-2 list-disc ps-5">
                        {effectivePermissions.map((permission) => (
                            <li key={permission}>
                                <code>{permission}</code>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            <section className="rounded-md border p-4">
                <h2 className="font-medium">{t('Audit history')}</h2>
                <ul className="mt-2 space-y-2">
                    {auditHistory.map((item) => (
                        <li key={`${item.action}-${item.occurred_at}`}>
                            <code>{item.action}</code> — {item.result} —{' '}
                            {item.occurred_at}
                        </li>
                    ))}
                </ul>
            </section>
        </section>
    );
}

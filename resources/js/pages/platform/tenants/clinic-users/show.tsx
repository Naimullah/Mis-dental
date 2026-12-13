import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { useTrans } from '@/lib/i18n';

export default function ClinicUserShow({
    account,
    memberships,
    effectivePermissions,
    auditHistory,
}: {
    account: {
        id: number;
        username: string;
        name: string;
        email: string;
        scope: 'clinic';
        is_active: boolean;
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
}) {
    const { t } = useTrans();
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
                    <dt className="font-medium">{t('Last login')}</dt>
                    <dd>{date(account.last_login_at)}</dd>
                </div>
            </dl>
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

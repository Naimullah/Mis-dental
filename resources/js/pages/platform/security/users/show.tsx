import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { useTrans } from '@/lib/i18n';

type Account = {
    id: number;
    username: string;
    name: string;
    email: string;
    scope: 'platform';
    is_active: boolean;
    locale_code: string | null;
    last_login_at: string | null;
    email_verified_at: string | null;
    created_at: string | null;
    updated_at: string | null;
};

export default function PlatformUserShow({
    account,
    roles,
    effectivePermissions,
    auditHistory,
    roleAssignmentHistory = [],
}: {
    account: Account;
    roles: { id: number; code: string; name: string }[];
    effectivePermissions: string[];
    auditHistory: {
        action: string;
        occurred_at: string;
        actor_id: number | null;
        result: string;
        scope: string;
        source: string;
    }[];
    roleAssignmentHistory?: {
        role_code: string;
        action: string;
        occurred_at: string;
        actor_name: string | null;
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
                <div>
                    <dt className="font-medium">{t('Created at')}</dt>
                    <dd>{date(account.created_at)}</dd>
                </div>
                <div>
                    <dt className="font-medium">{t('Updated at')}</dt>
                    <dd>{date(account.updated_at)}</dd>
                </div>
            </dl>
            <div className="grid gap-6 md:grid-cols-2">
                <section className="rounded-md border p-4">
                    <h2 className="font-medium">{t('Assigned role')}</h2>
                    <ul className="mt-2 list-disc ps-5">
                        {roles.map((role) => (
                            <li key={role.id}>{role.code}</li>
                        ))}
                    </ul>
                </section>
                <section className="rounded-md border p-4">
                    <h2 className="font-medium">
                        {t('Effective permissions')}
                    </h2>
                    <ul className="mt-2 list-disc ps-5">
                        {effectivePermissions.map((permission) => (
                            <li key={permission}>
                                <code>{permission}</code>
                            </li>
                        ))}
                    </ul>
                </section>
            </div>
            <section className="rounded-md border p-4">
                <h2 className="font-medium">{t('Role assignment history')}</h2>
                {roleAssignmentHistory.length === 0 ? (
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t('No role assignment history.')}
                    </p>
                ) : (
                    <ul className="mt-2 space-y-2">
                        {roleAssignmentHistory.map((item) => (
                            <li
                                key={`${item.role_code}-${item.action}-${item.occurred_at}`}
                            >
                                <code>{item.role_code}</code> —{' '}
                                {t(
                                    item.action === 'granted'
                                        ? 'Granted'
                                        : 'Revoked',
                                )}{' '}
                                — {item.occurred_at}
                                {item.actor_name ? ` — ${item.actor_name}` : ''}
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

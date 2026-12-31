import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Row = {
    id: number;
    feature_code: string;
    enabled: boolean;
    limit_value: number | null;
};
type Filters = {
    q: string | null;
    state: string | null;
    sort: string;
    direction: string;
};
const planUrl = '/platform/subscription-plans';
const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

export default function PlanEntitlements({
    plan,
    entitlements,
    filters,
    features,
    canManage,
}: {
    plan: { id: number; code: string; name: string };
    entitlements: {
        data: Row[];
        next_page_url: string | null;
        prev_page_url: string | null;
    };
    filters: Filters;
    features: Record<string, { label: string; quota: boolean }>;
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const url = planUrl + '/' + plan.id + '/entitlements';
    const [query, setQuery] = useState(filters);
    const form = useForm({ feature_code: '', enabled: true, limit_value: '' });
    const selected = features[form.data.feature_code];
    const [loading, setLoading] = useState(false);
    const visit = {
        onStart: () => setLoading(true),
        onFinish: () => setLoading(false),
    };

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            limit_value:
                selected?.quota && data.enabled && data.limit_value !== ''
                    ? Number(data.limit_value)
                    : null,
        }));
        form.put(url, { preserveScroll: true, onSuccess: () => form.reset() });
    }

    return (
        <section dir={direction} className="module-index">
            <Head title={t('Entitlements')} />
            <Link href={planUrl} className="underline underline-offset-2">
                {t('Subscription plans')}
            </Link>
            <Heading
                title={t('Entitlements')}
                description={plan.name + ' (' + plan.code + ')'}
            />
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query, visit);
                }}
            >
                <label>
                    {t('Search')}
                    <Input
                        maxLength={64}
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
                        value={query.state ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, state: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        <option value="enabled">{t('Enabled')}</option>
                        <option value="disabled">{t('Disabled')}</option>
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
                        <option value="feature_code">
                            {t('Feature code')}
                        </option>
                        <option value="enabled">{t('Status')}</option>
                        <option value="limit_value">{t('Quota limit')}</option>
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
            {Object.keys(features).length === 0 && (
                <p>{t('No plan features have been approved.')}</p>
            )}
            {canManage && Object.keys(features).length > 0 && (
                <form
                    id="entitlement-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={save}
                >
                    <label className="grid gap-1">
                        {t('Feature code')}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.feature_code}
                            onChange={(event) =>
                                form.setData({
                                    feature_code: event.target.value,
                                    enabled: true,
                                    limit_value: '',
                                })
                            }
                        >
                            <option value="">{t('Choose a feature')}</option>
                            {Object.entries(features).map(([code, feature]) => (
                                <option key={code} value={code}>
                                    {t(feature.label)}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={form.errors.feature_code} />
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.enabled}
                            onChange={(event) =>
                                form.setData('enabled', event.target.checked)
                            }
                        />
                        {t('Enabled')}
                    </label>
                    <InputError message={form.errors.enabled} />
                    {selected?.quota && form.data.enabled && (
                        <label className="grid gap-1">
                            {t('Quota limit')}
                            <Input
                                type="number"
                                min={0}
                                max={2147483647}
                                value={form.data.limit_value}
                                placeholder={t('Unlimited')}
                                onChange={(event) =>
                                    form.setData(
                                        'limit_value',
                                        event.target.value,
                                    )
                                }
                            />
                            <InputError message={form.errors.limit_value} />
                        </label>
                    )}
                    <Button disabled={form.processing}>{t('Save')}</Button>
                    {form.recentlySuccessful && (
                        <p role="status">{t('Saved.')}</p>
                    )}
                </form>
            )}
            {loading && <p role="status">{t('Loading…')}</p>}
            <div className="overflow-x-auto" aria-busy={loading}>
                <table className="w-full text-start text-sm">
                    <thead>
                        <tr className="border-b">
                            <th scope="col" className="p-3 text-start">
                                {t('Feature code')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Status')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Quota limit')}
                            </th>
                            {canManage && (
                                <th scope="col" className="p-3 text-start">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {entitlements.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>{row.feature_code}</bdi>
                                </th>
                                <td className="p-3">
                                    {t(row.enabled ? 'Enabled' : 'Disabled')}
                                </td>
                                <td className="p-3">
                                    {row.limit_value ??
                                        (row.enabled &&
                                        features[row.feature_code]?.quota
                                            ? t('Unlimited')
                                            : '—')}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        {features[row.feature_code] && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <a
                                                    href="#entitlement-editor"
                                                    onClick={() => {
                                                        form.clearErrors();
                                                        form.setData({
                                                            feature_code:
                                                                row.feature_code,
                                                            enabled:
                                                                row.enabled,
                                                            limit_value:
                                                                row.limit_value ===
                                                                null
                                                                    ? ''
                                                                    : String(
                                                                          row.limit_value,
                                                                      ),
                                                        });
                                                    }}
                                                >
                                                    {t('Edit')}
                                                </a>
                                            </Button>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {entitlements.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 4 : 3} className="p-3">
                                    {t('No entitlements found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {(entitlements.prev_page_url || entitlements.next_page_url) && (
                <nav aria-label={t('Pagination')} className="flex gap-3">
                    {entitlements.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={entitlements.prev_page_url} {...visit}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    {entitlements.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={entitlements.next_page_url} {...visit}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}

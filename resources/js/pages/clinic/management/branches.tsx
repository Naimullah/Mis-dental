import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';

type Branch = {
    id: number;
    code: string;
    name: string;
    status: string;
    time_zone: string | null;
    is_main_branch: boolean;
    memberships_url: string | null;
    licenses_url?: string | null;
};

export default function ClinicBranches({
    clinic,
    branches,
}: {
    clinic: { id: number; code: string; name: string };
    branches: Branch[];
}) {
    const { t, direction } = useTrans();

    return (
        <section dir={direction} className="module-index">
            <Head title={t('Clinic branches')} />
            <Heading title={t('Clinic branches')} description={`${clinic.code} — ${clinic.name}`} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            <th scope="col" className="p-3 text-start">{t('Branch')}</th>
                            <th scope="col" className="p-3 text-start">{t('Status')}</th>
                            <th scope="col" className="p-3 text-start">{t('Time zone')}</th>
                            <th scope="col" className="p-3 text-start">{t('Actions')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {branches.map((branch) => (
                            <tr key={branch.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{branch.name}</bdi>
                                    <span className="ms-2 text-muted-foreground"><bdi dir="ltr">{branch.code}</bdi></span>
                                    {branch.is_main_branch && <span className="ms-2 text-muted-foreground">({t('Main branch')})</span>}
                                </td>
                                <td className="p-3">{t(branch.status)}</td>
                                <td className="p-3"><bdi dir="ltr">{branch.time_zone ?? '—'}</bdi></td>
                                <td className="p-3">
                                    {branch.memberships_url && (
                                        <Button asChild size="sm" variant="outline">
                                            <Link href={branch.memberships_url}>{t('Memberships and roles')}</Link>
                                        </Button>
                                    )}
                                    {branch.licenses_url && (
                                        <Button asChild size="sm" variant="outline">
                                            <Link href={branch.licenses_url}>{t('Branch licenses')}</Link>
                                        </Button>
                                    )}
                                </td>
                            </tr>
                        ))}
                        {branches.length === 0 && (
                            <tr><td className="p-3" colSpan={4}>{t('No branches found.')}</td></tr>
                        )}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

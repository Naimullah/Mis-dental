import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { useTrans } from '@/lib/i18n';

export default function PatientBranches({
    branches,
}: {
    branches: { id: number; name: string; url: string }[];
}) {
    const { t, direction } = useTrans();

    return (
        <main className="space-y-4 p-4 md:p-6" dir={direction}>
            <Head title={t('Patients')} />
            <Heading title={t('Patients')} description={t('Choose a branch')} />
            <ul className="space-y-2">
                {branches.map((branch) => (
                    <li key={branch.id}>
                        <Link className="underline" href={branch.url}>
                            <bdi>{branch.name}</bdi>
                        </Link>
                    </li>
                ))}
            </ul>
        </main>
    );
}

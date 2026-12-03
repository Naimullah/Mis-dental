import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';

export default function Forbidden() {
    const { t, direction } = useTrans();

    return (
        <section dir={direction} className="space-y-4 p-4">
            <Head title={t('Access denied')} />
            <Heading title={t('Access denied')} />
            <p role="alert">{t('You do not have access to this page.')}</p>
            <Button variant="outline" asChild>
                <Link href="/dashboard">{t('Back to dashboard')}</Link>
            </Button>
        </section>
    );
}

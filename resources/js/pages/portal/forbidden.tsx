import { Head } from '@inertiajs/react';
import { useTrans } from '@/lib/i18n';
export default function PortalForbidden() {
    const { t, direction } = useTrans();
    return (
        <main dir={direction} className="mx-auto max-w-xl space-y-4 p-8">
            <Head title={t('Access denied')} />
            <h1 className="text-xl font-semibold">{t('Access denied')}</h1>
            <p role="alert">{t('You do not have access to this page.')}</p>
        </main>
    );
}

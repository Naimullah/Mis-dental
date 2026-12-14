import { Head, router, setLayoutProps } from '@inertiajs/react';
import { CheckCircle2, Circle } from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import type { GuideStep } from '@/types/tutorial';

const URL = '/getting-started';

/** P05.02/P05.03 the signed-in user's onboarding steps and their own progress. */
export default function GettingStarted({
    steps,
    canTrack,
}: {
    steps: GuideStep[];
    canTrack: boolean;
}) {
    const { t } = useTrans();
    const [busy, setBusy] = useState<string | null>(null);
    const done = steps.filter((step) => step.completed_at !== null).length;
    const percent =
        steps.length === 0 ? 0 : Math.round((done / steps.length) * 100);

    useEffect(() => {
        setLayoutProps({
            breadcrumbs: [{ title: t('Getting started'), href: URL }],
        });
    }, [t]);

    const toggle = (step: GuideStep) => {
        setBusy(step.step_code);
        const url = `${URL}/${step.step_code}/complete`;
        const options = { preserveScroll: true, onFinish: () => setBusy(null) };

        if (step.completed_at === null) {
            router.post(url, {}, options);
        } else {
            router.delete(url, options);
        }
    };

    return (
        <>
            <Head title={t('Getting started')} />
            <div className="flex max-w-3xl flex-col gap-4 p-4">
                <Heading
                    title={t('Getting started')}
                    description={t('Work through these steps to get set up.')}
                />

                {steps.length === 0 ? (
                    <p className="rounded-lg border p-8 text-center text-muted-foreground">
                        {t('There are no steps for you yet.')}
                    </p>
                ) : (
                    <>
                        <div className="flex flex-col gap-2">
                            <p
                                className="text-sm text-muted-foreground"
                                aria-live="polite"
                            >
                                {t(':done of :total steps done', {
                                    done,
                                    total: steps.length,
                                })}
                            </p>
                            <div
                                className="h-2 w-full overflow-hidden rounded-full bg-muted"
                                role="progressbar"
                                aria-valuemin={0}
                                aria-valuemax={100}
                                aria-valuenow={percent}
                                aria-label={t('Progress')}
                            >
                                <div
                                    className="h-full bg-primary transition-all"
                                    style={{ width: `${percent}%` }}
                                />
                            </div>
                        </div>

                        <ol className="flex flex-col gap-3">
                            {steps.map((step, index) => {
                                const complete = step.completed_at !== null;
                                const Icon = complete ? CheckCircle2 : Circle;

                                return (
                                    <li
                                        key={step.step_code}
                                        className="flex gap-3 rounded-lg border p-4"
                                    >
                                        <Icon
                                            className={`mt-0.5 size-5 shrink-0 ${complete ? 'text-primary' : 'text-muted-foreground'}`}
                                            aria-hidden
                                        />
                                        <div className="flex flex-1 flex-col gap-1">
                                            <h3 className="font-medium">
                                                <span className="text-muted-foreground">
                                                    {index + 1}.{' '}
                                                </span>
                                                <bdi lang={step.locale_code}>
                                                    {step.title}
                                                </bdi>
                                            </h3>
                                            <p
                                                className="text-sm whitespace-pre-wrap text-muted-foreground"
                                                lang={step.locale_code}
                                            >
                                                <bdi>{step.description}</bdi>
                                            </p>
                                        </div>
                                        {canTrack && (
                                            <Button
                                                variant={
                                                    complete
                                                        ? 'outline'
                                                        : 'default'
                                                }
                                                size="sm"
                                                disabled={busy !== null}
                                                aria-pressed={complete}
                                                onClick={() => toggle(step)}
                                            >
                                                {complete
                                                    ? t('Mark as not done')
                                                    : t('Mark as done')}
                                            </Button>
                                        )}
                                    </li>
                                );
                            })}
                        </ol>
                    </>
                )}
            </div>
        </>
    );
}

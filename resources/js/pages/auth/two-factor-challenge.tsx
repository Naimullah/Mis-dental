import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export default function TwoFactorChallenge({
    challengeUrl,
}: {
    challengeUrl: string;
}) {
    const { t } = useTrans();
    const [recovery, setRecovery] = useState(false);
    const field = recovery ? 'recovery_code' : 'code';

    return (
        <div className="space-y-4">
            <Head title={t('Two-factor authentication')} />
            <h1 className="text-xl font-semibold">
                {t('Two-factor authentication')}
            </h1>
            <Form key={field} action={challengeUrl} method="post" resetOnError>
                {({ errors, processing }) => (
                    <div className="space-y-3">
                        <label className="grid gap-1 text-sm">
                            {recovery
                                ? t('Recovery code')
                                : t('Authenticator code')}
                            <Input
                                name={field}
                                required
                                autoComplete="one-time-code"
                                inputMode={recovery ? 'text' : 'numeric'}
                                dir="ltr"
                            />
                        </label>
                        <InputError message={errors[field]} />
                        <Button className="w-full" disabled={processing}>
                            {t('Verify')}
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            className="w-full"
                            disabled={processing}
                            onClick={() => setRecovery(!recovery)}
                        >
                            {recovery
                                ? t('Use an authenticator code')
                                : t('Use a recovery code')}
                        </Button>
                    </div>
                )}
            </Form>
        </div>
    );
}

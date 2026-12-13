import { Form, Head, usePage } from '@inertiajs/react';
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import CloseAccount from '@/components/close-account';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';
import { edit } from '@/routes/profile';
import type { Auth } from '@/types';
import { send } from '@/routes/verification';

type PageProps = {
    auth: Auth;
};

const preferenceFields = {
    preferred_calendar_code: 'Preferred calendar',
    preferred_numbering_system_code: 'Preferred digits',
    preferred_time_zone: 'Preferred time zone',
} as const;

type PreferenceField = keyof typeof preferenceFields;

export default function Profile({
    mustVerifyEmail,
    status,
    preferences,
    preferenceOptions,
    presentationDefaults,
}: {
    mustVerifyEmail: boolean;
    status?: string;
    preferences: Record<PreferenceField, string | null>;
    preferenceOptions: Record<PreferenceField, string[]>;
    presentationDefaults: {
        calendar: string | null;
        numberingSystem: string | null;
    };
}) {
    const { auth } = usePage<PageProps>().props;
    const { t, locale } = useTrans();
    const [selection, setSelection] = useState(preferences);
    const previewOptions: Intl.DateTimeFormatOptions = {
        dateStyle: 'medium',
        timeStyle: 'short',
        calendar:
            selection.preferred_calendar_code ||
            presentationDefaults.calendar ||
            undefined,
        numberingSystem:
            selection.preferred_numbering_system_code ||
            presentationDefaults.numberingSystem ||
            undefined,
    };
    let formatter = new Intl.DateTimeFormat(locale, previewOptions);
    if (selection.preferred_time_zone) {
        try {
            formatter = new Intl.DateTimeFormat(locale, {
                ...previewOptions,
                timeZone: selection.preferred_time_zone,
            });
        } catch (error) {
            if (!(error instanceof RangeError)) throw error;
        }
    }
    const preview = formatter.format(new Date());

    return (
        <>
            <Head title={t('Profile settings')} />

            <h1 className="sr-only">{t('Profile settings')}</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('Profile')}
                    description={t(
                        'Update your name, email address, and display preferences',
                    )}
                />

                <Form
                    {...ProfileController.update.form()}
                    options={{
                        preserveScroll: true,
                    }}
                    className="space-y-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">{t('Name')}</Label>

                                <Input
                                    id="name"
                                    className="mt-1 block w-full"
                                    defaultValue={auth.user.name}
                                    name="name"
                                    required
                                    autoComplete="name"
                                    placeholder={t('Full name')}
                                />

                                <InputError
                                    className="mt-2"
                                    message={errors.name}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {t('Email address')}
                                </Label>

                                <Input
                                    id="email"
                                    type="email"
                                    className="mt-1 block w-full"
                                    defaultValue={auth.user.email}
                                    name="email"
                                    required
                                    autoComplete="username"
                                    placeholder={t('Email address')}
                                />

                                <InputError
                                    className="mt-2"
                                    message={errors.email}
                                />
                            </div>

                            {mustVerifyEmail &&
                                auth.user.email_verified_at === null && (
                                    <div>
                                        <p className="-mt-4 text-sm text-muted-foreground">
                                            {t(
                                                'Your email address is unverified.',
                                            )}{' '}
                                            <Link
                                                href={send()}
                                                as="button"
                                                className="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                                            >
                                                {t(
                                                    'Click here to resend the verification email.',
                                                )}
                                            </Link>
                                        </p>

                                        {status ===
                                            'verification-link-sent' && (
                                            <div className="mt-2 text-sm font-medium text-green-600">
                                                {t(
                                                    'A new verification link has been sent to your email address.',
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}

                            {(
                                Object.keys(
                                    preferenceFields,
                                ) as PreferenceField[]
                            ).map((field) => (
                                <div key={field} className="grid gap-2">
                                    <Label htmlFor={field}>
                                        {t(preferenceFields[field])}
                                    </Label>
                                    <select
                                        id={field}
                                        name={field}
                                        className="w-full rounded-md border bg-background p-2"
                                        value={selection[field] ?? ''}
                                        onChange={(event) =>
                                            setSelection({
                                                ...selection,
                                                [field]: event.target.value,
                                            })
                                        }
                                    >
                                        <option value="">
                                            {t('Use default')}
                                        </option>
                                        {preferenceOptions[field].map(
                                            (code) => (
                                                <option key={code} value={code}>
                                                    {code}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                    <InputError message={errors[field]} />
                                </div>
                            ))}
                            <p>
                                {t('Date and time preview')}:{' '}
                                <bdi>{preview}</bdi>
                            </p>

                            <div className="flex items-center gap-4">
                                <Button
                                    disabled={processing}
                                    data-test="update-profile-button"
                                >
                                    {t('Save')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>

            <CloseAccount />
        </>
    );
}

Profile.layout = {
    breadcrumbs: [
        {
            title: 'Profile settings',
            href: edit(),
        },
    ],
};

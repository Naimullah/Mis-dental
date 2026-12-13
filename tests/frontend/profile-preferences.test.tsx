import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import Profile from '@/pages/settings/profile';

const page = vi.hoisted(() => ({
    auth: { user: { name: 'Test User', email: 'test@example.com' } },
    locale: 'en',
    translations: {} as Record<string, string>,
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: page }),
    Head: () => null,
    Link: () => null,
    Form: ({ children }: { children: (state: object) => ReactNode }) => (
        <form>{children({ processing: false, errors: {} })}</form>
    ),
}));
vi.mock('@/components/close-account', () => ({ default: () => null }));

it.each([
    ['en', {}, 'Preferred calendar'],
    ['fa-AF', dari, 'تقویم ترجیحی'],
    ['ps-AF', pashto, 'غوره کلیزه'],
] as const)(
    'renders stored preferences and a preview in %s',
    (locale, translations, label) => {
        page.locale = locale;
        page.translations = translations;
        const preferences = {
            preferred_calendar_code: 'persian',
            preferred_numbering_system_code: 'arabext',
            preferred_time_zone: 'Asia/Kabul',
        };
        const html = renderToStaticMarkup(
            <Profile
                mustVerifyEmail={false}
                preferences={preferences}
                preferenceOptions={{
                    preferred_calendar_code: ['persian'],
                    preferred_numbering_system_code: ['arabext'],
                    preferred_time_zone: ['Asia/Kabul'],
                }}
                presentationDefaults={{ calendar: null, numberingSystem: null }}
            />,
        );
        expect(html).toContain(label);
        for (const [field, value] of Object.entries(preferences)) {
            expect(html).toContain(`name="${field}"`);
            expect(html).toContain(`value="${value}" selected=""`);
        }
        expect(html).toMatch(/<bdi>[^<]*[۰-۹][^<]*<\/bdi>/u);
    },
);

import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import SettingsLayout from '@/layouts/settings/layout';
import PlatformUsers from '@/pages/platform/security/users/index';

const page = vi.hoisted(() => ({
    locale: 'en',
    translations: {} as Record<string, string>,
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children }: { children: ReactNode }) => <a>{children}</a>,
    router: { get: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: page, url: '/settings/profile' }),
}));

const account = {
    id: 1,
    username: 'zahra',
    name: 'Zahra',
    email: 'zahra@example.test',
    scope: 'platform' as const,
    is_active: true,
    locale_code: null,
    last_login_at: null,
    email_verified_at: null,
    created_at: null,
    assigned_roles: 'platform_admin',
};
const render = (data = [account], lastPage = 2) =>
    renderToStaticMarkup(
        <PlatformUsers
            accounts={
                {
                    data,
                    current_page: 1,
                    last_page: lastPage,
                    prev_page_url: null,
                    next_page_url: lastPage > 1 ? '/next' : null,
                } as Parameters<typeof PlatformUsers>[0]['accounts']
            }
            filters={{
                q: 'zah',
                sort: 'email',
                status: 'active',
                role: null,
                direction: 'desc',
            }}
            languageOptions={[]}
            roleOptions={[
                { code: 'platform_admin', name: 'Platform Administrator' },
            ]}
        />,
    );

describe('platform users', () => {
    it.each([
        ['en', {} as Record<string, string>],
        ['fa-AF', dari as Record<string, string>],
        ['ps-AF', pashto as Record<string, string>],
    ])('lists accounts with filters, sort and paging in %s', (locale, text) => {
        page.locale = locale;
        page.translations = text;
        const html = render();

        for (const key of [
            'Platform users',
            'Add user',
            'Never',
            'Edit',
            'Deactivate',
            'Next',
        ]) {
            expect(html).toContain(text[key] ?? key);
        }

        expect(html).toContain('value="zah"');
        expect(html).toContain('value="active" selected=""');
        expect(html).toContain('aria-sort="descending"');
        expect(html).toContain('<bdi dir="ltr">zahra@example.test</bdi>');
    });

    it('offers activation for an inactive account and shows an empty list', () => {
        page.locale = 'en';
        page.translations = {};

        expect(render([{ ...account, is_active: false }])).toContain(
            '>Activate<',
        );
        const empty = render([], 1);
        expect(empty).toContain('No users found.');
        expect(empty).not.toContain('Page 1 of');
    });
});

describe('account settings frame', () => {
    it.each([
        ['fa-AF', dari as Record<string, string>],
        ['ps-AF', pashto as Record<string, string>],
    ])('is translated in %s', (_locale, text) => {
        page.translations = text;
        const html = renderToStaticMarkup(<SettingsLayout>x</SettingsLayout>);

        for (const key of [
            'Settings',
            'Manage your profile and account settings',
            'Profile',
            'Security',
            'Appearance',
        ]) {
            expect(text[key]).toBeTruthy();
            expect(html).toContain(text[key]);
        }
    });
});

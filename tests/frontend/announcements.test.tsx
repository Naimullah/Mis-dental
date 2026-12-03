import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import AnnouncementFeed from '@/pages/announcements';
import Announcements from '@/pages/platform/tenants/clinics/announcements/index';
import Translations from '@/pages/platform/tenants/clinics/announcements/translations';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn(), delete: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: 'rtl',
        locale: 'fa-AF',
        t: (message: string) => message,
    }),
}));

const script = '<script>alert(1)</script>';
const row = (status: 'draft' | 'published' | 'archived', id: number) => ({
    id,
    branch_id: null,
    branch: null,
    title: `Notice ${id} ${script}`,
    body: 'Body',
    status,
    published_at: null,
    expires_at: null,
    created_by: 'Owner',
    translation_count: 2,
});
const listing = (status: 'draft' | 'published' | 'archived') => ({
    clinic: { id: 50, name: 'Clinic' },
    url: '/platform/tenants/clinics/50/announcements',
    filters: {
        q: null,
        status: null,
        branch_id: null,
        sort: 'id',
        direction: 'desc',
    },
    announcements: {
        data: [row(status, 1)],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/next',
    },
    branches: [{ id: 3, name: 'Main' }],
    canManage: true,
});

describe('announcement management', () => {
    it('offers publish and archive for a draft, in RTL, with escaped text', () => {
        const html = renderToStaticMarkup(
            <Announcements {...listing('draft')} />,
        );

        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Add announcement');
        expect(html).toContain('>Publish<');
        expect(html).toContain('>Archive<');
        expect(html).toContain('href="/next"');
        expect(html).not.toContain(script);
        expect(html).toContain('&lt;script&gt;');
    });

    it('does not offer publish once published, nor changes once archived', () => {
        expect(
            renderToStaticMarkup(<Announcements {...listing('published')} />),
        ).not.toContain('>Publish<');

        const archived = renderToStaticMarkup(
            <Announcements {...listing('archived')} />,
        );
        expect(archived).not.toContain('>Edit<');
        expect(archived).not.toContain('>Archive<');
    });

    it('is read only without the manage permission', () => {
        const html = renderToStaticMarkup(
            <Announcements {...listing('draft')} canManage={false} />,
        );

        expect(html).not.toContain('Add announcement');
        expect(html).not.toContain('>Publish<');
        expect(html).toContain('Translations');
    });
});

describe('announcement translations', () => {
    const props = {
        clinic: { id: 50, name: 'Clinic' },
        backUrl: '/back',
        url: '/translations',
        original: { title: 'Original', body: script },
        rows: [{ locale_code: 'fa-AF', title: 'عنوان', body: 'متن' }],
        languageOptions: [
            {
                code: 'fa-AF',
                english_name: 'Dari',
                text_direction: 'RTL',
                available: true,
            },
        ],
        canManage: true,
    };

    it('shows the original, the translation and the editor safely', () => {
        const html = renderToStaticMarkup(<Translations {...props} />);

        expect(html).toContain('عنوان');
        expect(html).toContain('>Remove<');
        expect(html).not.toContain(script);
    });

    it('hides the editor without permission', () => {
        const html = renderToStaticMarkup(
            <Translations {...props} canManage={false} />,
        );

        expect(html).not.toContain('>Remove<');
        expect(html).not.toContain('<textarea');
    });
});

describe('announcement feed', () => {
    const notice = {
        id: 1,
        title: 'عنوان',
        body: script,
        locale_code: 'fa-AF',
        direction: 'rtl',
        branch: null,
        published_at: null,
    };

    it('shows notices in their own direction as plain text', () => {
        const html = renderToStaticMarkup(
            <AnnouncementFeed
                filters={{ q: null }}
                announcements={{
                    data: [notice],
                    prev_page_url: null,
                    next_page_url: null,
                }}
            />,
        );

        expect(html).toContain('Whole clinic');
        expect(html).not.toContain(script);
        expect(html).toContain('&lt;script&gt;');
    });

    it('says when there is nothing to read', () => {
        expect(
            renderToStaticMarkup(
                <AnnouncementFeed
                    filters={{ q: null }}
                    announcements={{
                        data: [],
                        prev_page_url: null,
                        next_page_url: null,
                    }}
                />,
            ),
        ).toContain('No announcements found.');
    });
});

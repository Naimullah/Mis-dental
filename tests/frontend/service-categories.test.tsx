import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ServiceCategories from '@/pages/platform/master-data/service-categories/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const props = {
    filters: { q: null, state: null, sort: 'name', direction: 'asc' },
    categories: {
        data: [
            {
                id: 1,
                code: 'END',
                name: 'Endodontics',
                parent_id: null,
                parent_name: null,
                is_active: true,
            },
            {
                id: 2,
                code: 'RCT',
                name: 'Root canal',
                parent_id: 1,
                parent_name: 'Endodontics',
                is_active: false,
            },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/next',
    },
    parentOptions: [
        { id: 1, code: 'END', name: 'Endodontics', is_active: true },
        { id: 2, code: 'RCT', name: 'Root canal', is_active: false },
    ],
    canManage: true,
};

describe('service categories', () => {
    it('lists categories with actions for managers in RTL', () => {
        const html = renderToStaticMarkup(<ServiceCategories {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('>Add service category<');
        expect(html).toContain('>Deactivate<');
        expect(html).toContain('>Reactivate<');
        expect(html).toContain('<bdi>Endodontics</bdi>');
        expect(html).toContain('href="/next"');
        expect(html).not.toContain('>Root canal</option>');
    });

    it('shows no editor or actions to viewers', () => {
        const html = renderToStaticMarkup(
            <ServiceCategories {...props} canManage={false} />,
        );
        expect(html).not.toContain('Add service category');
        expect(html).not.toContain('Deactivate');
        expect(html).not.toContain('>Actions<');
    });

    it('shows translated names and offers translations to translators', () => {
        const row = {
            ...props.categories.data[1],
            localized_name: 'درمان ریشه',
            parent_localized_name: 'اندودونتیکس',
        };
        const html = renderToStaticMarkup(
            <ServiceCategories
                {...props}
                canManage={false}
                canManageTranslations
                translationLocales={[
                    {
                        code: 'fa-AF',
                        english_name: 'Dari',
                        native_name: 'دری',
                        is_active: true,
                    },
                ]}
                categories={{ ...props.categories, data: [row] }}
            />,
        );
        expect(html).toContain('<bdi>درمان ریشه</bdi>');
        expect(html).toContain('<bdi>اندودونتیکس</bdi>');
        expect(html).toContain('>Translations</button>');
        expect(html).not.toContain('Reactivate');
    });

    it('says when there are no categories', () => {
        const html = renderToStaticMarkup(
            <ServiceCategories
                {...props}
                categories={{ ...props.categories, data: [], last_page: 1 }}
            />,
        );
        expect(html).toContain('No service categories found.');
    });
});

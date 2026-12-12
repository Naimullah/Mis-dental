import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import Services from '@/pages/platform/master-data/services/index';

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

const row = {
    id: 1,
    code: 'RCT',
    name: 'Root canal',
    category_id: 4,
    category_name: 'Endodontics',
    category_localized_name: 'اندودونتیکس',
    default_duration_minutes: 60,
    is_active: true,
};
const props = {
    filters: {
        q: null,
        category: null,
        state: null,
        sort: 'name',
        direction: 'asc',
    },
    services: {
        data: [
            row,
            {
                ...row,
                id: 2,
                code: 'OLD',
                default_duration_minutes: null,
                is_active: false,
            },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/next',
    },
    categoryOptions: [
        { id: 4, name: 'Endodontics', is_active: true },
        { id: 5, name: 'Retired', is_active: false },
    ],
    canManage: true,
};

describe('services', () => {
    it('lists services with actions for managers in RTL', () => {
        const html = renderToStaticMarkup(<Services {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('>Add service<');
        expect(html).toContain('>Deactivate<');
        expect(html).toContain('>Reactivate<');
        expect(html).toContain('<bdi>اندودونتیکس</bdi>');
        expect(html).toContain('href="/next"');
        // The inactive category is offered as a filter but not for a new service.
        expect(html.match(/>Retired<\/option>/g)).toHaveLength(1);
    });

    it('shows no editor or actions to viewers', () => {
        const html = renderToStaticMarkup(
            <Services {...props} canManage={false} />,
        );
        expect(html).not.toContain('Add service');
        expect(html).not.toContain('Deactivate');
        expect(html).not.toContain('>Actions<');
    });

    it('offers translating on its own and shows the translated name', () => {
        const html = renderToStaticMarkup(
            <Services
                {...props}
                canManage={false}
                canManageTranslations
                services={{
                    ...props.services,
                    data: [{ ...row, localized_name: 'درمان کانال' }],
                }}
            />,
        );
        expect(html).toContain('>Translations<');
        expect(html).toContain('درمان کانال');
        expect(html).toContain('>Actions<');
        expect(html).not.toContain('Deactivate');
        expect(renderToStaticMarkup(<Services {...props} />)).not.toContain(
            '>Translations<',
        );
    });

    it('says when there are no services', () => {
        const html = renderToStaticMarkup(
            <Services
                {...props}
                services={{ ...props.services, data: [], last_page: 1 }}
            />,
        );
        expect(html).toContain('No services found.');
    });
});

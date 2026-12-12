import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import Translations from '@/pages/platform/tenants/clinics/departments/translations';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const props = {
    clinic: { id: 50, name: 'Clinic' },
    type: 'department' as const,
    original: 'Surgery',
    backUrl: '/platform/tenants/clinics/50/departments',
    translationsUrl: '/platform/tenants/clinics/50/departments/1/translations',
    filters: { q: null, locale: null, sort: 'locale_code', direction: 'asc' },
    nameTranslationRows: {
        data: [{ locale_code: 'fa-AF', display_name: 'جراحی' }],
        prev_page_url: null,
        next_page_url: null,
    },
    nameTranslationLocales: [
        {
            code: 'fa-AF',
            english_name: 'Dari',
            text_direction: 'RTL',
            available: true,
        },
    ],
    canManage: true,
};

describe('department and position translations', () => {
    it('shows the original, the translations and the editor in RTL', () => {
        const html = renderToStaticMarkup(<Translations {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Surgery');
        expect(html).toContain('جراحی');
        expect(html).toContain('>Remove<');
        expect(html).toContain('Department translations');
    });

    it('is read only without the manage permission', () => {
        const html = renderToStaticMarkup(
            <Translations {...props} type="position" canManage={false} />,
        );
        expect(html).toContain('Position translations');
        expect(html).not.toContain('>Remove<');
        expect(html).not.toContain('Add or edit a translation');
    });
});

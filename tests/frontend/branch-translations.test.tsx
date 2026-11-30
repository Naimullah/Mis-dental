import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import BranchTranslationsIndex from '@/pages/platform/tenants/clinics/branches/translations/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { delete: vi.fn() },
    setLayoutProps: vi.fn(),
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        put: vi.fn(),
    }),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: 'ltr',
        t: (message: string) => message,
    }),
}));

const base = {
    clinic: { id: 1, name: 'Smile Dental' },
    branch: { id: 2, name: 'Main' },
    branchTranslationsUrl:
        '/platform/tenants/clinics/1/branches/2/translations',
    translationLocales: [
        {
            code: 'fa-AF',
            english_name: 'Dari',
            native_name: 'دری',
            is_active: true,
        },
        {
            code: 'ps-AF',
            english_name: 'Pashto',
            native_name: 'پښتو',
            is_active: false,
        },
    ],
    branchTranslationRows: [
        {
            locale_code: 'fa-AF',
            display_name: 'شعبه مرکزی',
            public_description: null,
        },
        {
            locale_code: 'ps-AF',
            display_name: 'مرکزي څانګه',
            public_description: 'توضیح',
        },
    ],
    canManage: true,
};

describe('branch translations page', () => {
    it('lists languages with names and offers edit and remove to managers', () => {
        const html = renderToStaticMarkup(
            <BranchTranslationsIndex {...base} />,
        );
        expect(html).toContain('Branch translations');
        expect(html).toContain('شعبه مرکزی');
        expect(html).toContain('مرکزي څانګه');
        expect(html).toContain('>Edit<');
        expect(html.match(/>Remove</g)).toHaveLength(2);
    });

    it('does not offer editing for a disabled language', () => {
        const html = renderToStaticMarkup(
            <BranchTranslationsIndex {...base} />,
        );
        // Only the enabled Dari row has an edit button; the disabled Pashto row can only be removed.
        expect(html.match(/>Edit</g)).toHaveLength(1);
    });

    it('shows an add button for a language without a translation', () => {
        const html = renderToStaticMarkup(
            <BranchTranslationsIndex {...base} branchTranslationRows={[]} />,
        );
        expect(html).toContain('>Add<');
        expect(html).not.toContain('>Remove<');
    });

    it('is read only without manage access', () => {
        const html = renderToStaticMarkup(
            <BranchTranslationsIndex {...base} canManage={false} />,
        );
        expect(html).toContain('شعبه مرکزی');
        expect(html).not.toContain('>Edit<');
        expect(html).not.toContain('>Remove<');
        expect(html).not.toContain('Actions');
    });
});

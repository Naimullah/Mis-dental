import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicUiTranslations from '@/pages/platform/tenants/clinics/ui-translations/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
}));
vi.mock('@/lib/i18n', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/i18n')>()),
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const props = {
    clinic: { id: 50, name: 'Smile Clinic' },
    clinicUiTranslationsUrl: '/platform/tenants/clinics/50/ui-translations',
    filters: {
        q: null,
        locale: null,
        status: null,
        sort: 'updated_at',
        direction: 'desc',
    },
    overrides: {
        data: [
            {
                id: 1,
                locale_code: 'fa-AF',
                translation_key: 'clinic.welcome',
                message_text: 'Greetings, :clinic',
                review_status: 'pending' as const,
                version: 'version',
            },
        ],
        prev_page_url: null,
        next_page_url: null,
    },
    catalog: { 'clinic.welcome': 'Welcome to :clinic' },
    eligibleLocales: ['fa-AF'],
    canEdit: false,
    canReview: false,
};

describe('clinic interface translation overrides', () => {
    it('shows a plain-text preview and the source with RTL layout', () => {
        const html = renderToStaticMarkup(<ClinicUiTranslations {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Greetings, Smile Clinic');
        expect(html).toContain('Welcome to :clinic');
        expect(html).not.toContain('>Approve</button>');
        expect(html).not.toContain('Submit for review');
    });

    it('keeps edit and review controls independent', () => {
        const editor = renderToStaticMarkup(
            <ClinicUiTranslations {...props} canEdit />,
        );
        expect(editor).toContain('Submit for review');
        expect(editor).not.toContain('>Approve</button>');
        const reviewer = renderToStaticMarkup(
            <ClinicUiTranslations {...props} canReview />,
        );
        expect(reviewer).toContain('>Approve</button>');
        expect(reviewer).toContain('>Reject</button>');
        expect(reviewer).not.toContain('Submit for review');
    });
});

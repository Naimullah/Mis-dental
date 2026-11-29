import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ToothNumberingSystemsIndex from '@/pages/platform/master-data/tooth-numbering-systems/index';
import type { ToothNumberingSystemRow } from '@/types/tooth-numbering';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { patch: vi.fn() },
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
        t: (message: string, params: Record<string, string | number> = {}) =>
            Object.entries(params).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
    }),
}));

const fdi: ToothNumberingSystemRow = {
    code: 'fdi',
    name: 'FDI (ISO 3950)',
    is_active: true,
    is_default: true,
    has_mapping: true,
};
const universal: ToothNumberingSystemRow = {
    code: 'universal',
    name: 'Universal (ADA)',
    is_active: true,
    is_default: false,
    has_mapping: true,
};
const unmapped: ToothNumberingSystemRow = {
    code: 'unmapped',
    name: 'Unmapped',
    is_active: false,
    is_default: false,
    has_mapping: false,
};

const render = (canManage: boolean, systems = [fdi, universal, unmapped]) =>
    renderToStaticMarkup(
        <ToothNumberingSystemsIndex systems={systems} canManage={canManage} />,
    );

describe('Tooth numbering systems screen', () => {
    it('lists systems with the default badge and status', () => {
        const screen = render(true);

        expect(screen).toContain('FDI (ISO 3950)');
        expect(screen).toContain('Default');
        expect(screen).toContain('Inactive');
        expect(screen.match(/Edit<\/button>/g)?.length).toBe(3);
    });

    it('offers turn off only for non-default active systems and turn on only with a mapping', () => {
        const screen = render(true);

        expect(screen.match(/Turn off<\/button>/g)?.length).toBe(1);
        expect(screen).not.toContain('Turn on</button>');
    });

    it('is read-only without the manage permission', () => {
        const screen = render(false);

        expect(screen).toContain('universal');
        expect(screen).not.toContain('Edit</button>');
        expect(screen).not.toContain('Turn off</button>');
        expect(screen).not.toContain('Translations</button>');
    });

    it('displays localized names and offers translation editing independently', () => {
        const screen = renderToStaticMarkup(
            <ToothNumberingSystemsIndex
                systems={[{ ...fdi, localized_name: 'اف‌دی‌آی' }]}
                canManage={false}
                canTranslate
                translationLocales={[
                    {
                        code: 'fa-AF',
                        english_name: 'Dari',
                        native_name: 'دری',
                        is_active: true,
                    },
                ]}
            />,
        );

        expect(screen).toContain('اف‌دی‌آی');
        expect(screen).toContain('Translations</button>');
        expect(screen).not.toContain('Edit</button>');
    });
});

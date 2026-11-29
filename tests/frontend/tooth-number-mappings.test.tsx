import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ToothNumberMappingsIndex from '@/pages/platform/master-data/tooth-number-mappings/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn() },
    setLayoutProps: vi.fn(),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: 'ltr',
        t: (message: string, params: Record<string, string | number> = {}) =>
            Object.entries(params).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
    }),
}));

const systems = [
    { code: 'fdi', name: 'FDI (ISO 3950)', is_active: true },
    { code: 'palmer', name: 'Palmer', is_active: false },
];
const filters = {
    q: '',
    dentition: '' as const,
    sort: 'tooth_code' as const,
    direction: 'asc' as const,
    per_page: 25,
};
const page = (data: object[]) => ({
    data,
    current_page: 1,
    last_page: 1,
    prev_page_url: null,
    next_page_url: null,
});

describe('tooth number mappings page', () => {
    it('shows one column per system and read-only rows', () => {
        const html = renderToStaticMarkup(
            <ToothNumberMappingsIndex
                mappings={
                    page([
                        {
                            id: 1,
                            tooth_code: '11',
                            tooth_name: 'Upper right central incisor',
                            dentition_type: 'permanent',
                            codes: { fdi: '11', palmer: '1┘' },
                        },
                    ]) as never
                }
                filters={filters}
                systems={systems}
            />,
        );

        expect(html).toContain('FDI (ISO 3950)');
        expect(html).toContain('Palmer');
        expect(html).toContain('1┘');
        expect(html).toContain('Upper right central incisor');
        expect(html).toContain('Read-only');
        expect(html).not.toMatch(/Edit<\/button>/);
        expect(html).not.toContain('<textarea');
    });

    it('shows the empty state', () => {
        const html = renderToStaticMarkup(
            <ToothNumberMappingsIndex
                mappings={page([]) as never}
                filters={filters}
                systems={systems}
            />,
        );

        expect(html).toContain('No tooth mappings found.');
    });
});

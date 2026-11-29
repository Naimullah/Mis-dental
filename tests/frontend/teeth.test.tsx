import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import TeethIndex from '@/pages/platform/master-data/teeth';

const page = vi.hoisted(() => ({
    props: { translations: {}, direction: 'ltr' },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: ReactNode }) => (
        <a href={href}>{children}</a>
    ),
    usePage: () => page,
}));

describe('teeth catalog', () => {
    it.each([
        [
            'ltr',
            {},
            'Upper right central incisor',
            'Apply filters',
            'universal',
            '8',
        ],
        [
            'rtl',
            dari,
            'دندان پیشین مرکزی بالا راست',
            dari['Apply filters'],
            'palmer',
            '1┘',
        ],
        [
            'rtl',
            pashto,
            'پورته ښی منځنی پرېکوونکی غاښ',
            pashto['Apply filters'],
            'palmer',
            '1┘',
        ],
    ])(
        'renders tooth labels and controls in %s layout',
        (direction, translations, name, apply, numbering, displayCode) => {
            page.props = { direction, translations };
            const html = renderToStaticMarkup(
                <TeethIndex
                    teeth={{
                        data: [
                            {
                                id: 1,
                                tooth_code: '11',
                                display_code: displayCode,
                                tooth_name: 'Upper right central incisor',
                                localized_name:
                                    direction === 'rtl' ? name : null,
                                dentition_type: 'permanent',
                            },
                        ],
                        current_page: 1,
                        last_page: 2,
                        from: 1,
                        to: 10,
                        total: 11,
                        per_page: 10,
                        prev_page_url: null,
                        next_page_url: `/platform/master-data/teeth?dentition=permanent&numbering=${numbering}&page=2`,
                    }}
                    filters={{
                        q: '11',
                        dentition: 'permanent',
                        sort: 'tooth_code',
                        direction: 'asc',
                        per_page: 10,
                        numbering,
                    }}
                    numberingSystems={[
                        { code: 'fdi', name: 'FDI (ISO 3950)' },
                        { code: 'universal', name: 'Universal (ADA)' },
                        { code: 'palmer', name: 'Palmer' },
                    ]}
                    canManageTranslations={direction === 'rtl'}
                />,
            );

            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain('<bdi dir="ltr">11</bdi>');
            expect(html).toContain(`<bdi dir="ltr">${displayCode}</bdi>`);
            expect(html).toContain(`value="${numbering}" selected=""`);
            expect(html).toContain(name);
            if (direction === 'rtl') {
                expect(html).toContain(translate(translations, 'Translations'));
            } else {
                expect(html).not.toContain('Translations');
            }
            expect(html).toContain(apply);
            expect(html).toContain(
                `dentition=permanent&amp;numbering=${numbering}&amp;page=2`,
            );
        },
    );
});

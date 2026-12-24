import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import BranchAddressesIndex from '@/pages/platform/tenants/clinics/branches/addresses';

const page = vi.hoisted(() => ({
    props: { direction: 'ltr', translations: {} },
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    usePage: () => page,
    Link: ({ href, children }: { href: string; children: ReactNode }) => (
        <a href={href}>{children}</a>
    ),
}));

describe('branch addresses', () => {
    it.each([
        ['ltr', {}, true],
        ['rtl', dari, true],
        ['rtl', pashto, false],
    ] as const)(
        'renders scoped results and actions in %s',
        (direction, translations, canManage) => {
            page.props = { direction, translations };
            const url = '/platform/tenants/clinics/3/branches/7/addresses';
            const html = renderToStaticMarkup(
                <BranchAddressesIndex
                    clinic={{ id: 3, name: 'Clinic' }}
                    branch={{ id: 7, name: 'Branch', country_iso2: 'AF' }}
                    branchAddressesUrl={url}
                    addresses={{
                        data: [
                            {
                                id: 1,
                                address_type: 'operating',
                                city_or_locality: 'Kabul',
                                district_or_neighborhood: null,
                                administrative_area_id: 3,
                                administrative_area: { canonical_name: 'Kabul' },
                                street_address: 'Garden Street',
                                building_name: null,
                                postal_code: null,
                                landmark: null,
                                directions: null,
                                latitude: null,
                                longitude: null,
                                is_primary: true,
                                deleted_at: null,
                            },
                        ],
                        current_page: 1,
                        last_page: 2,
                        from: 1,
                        to: 1,
                        total: 2,
                        per_page: 10,
                        state: 'active',
                        prev_page_url: null,
                        next_page_url: url + '?primary=yes&page=2',
                    }}
                    filters={{
                        q: 'Kabul',
                        type: 'operating',
                        primary: 'yes',
                        area: '',
                        sort: 'city_or_locality',
                        dir: 'asc',
                        per_page: 10,
                    }}
                    areas={[]}
                    canManage={canManage}
                />,
            );
            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain(translate(translations, 'Branch addresses'));
            expect(html).toContain(translate(translations, 'Record status'));
            expect(html).toContain('Garden Street');
            expect(html).toContain('primary=yes&amp;page=2');
            expect(
                html.includes(`${translate(translations, 'Edit')}</button>`),
            ).toBe(canManage);
            expect(html.includes(`${translate(translations, 'Remove')}</button>`)).toBe(canManage);
        },
    );
});

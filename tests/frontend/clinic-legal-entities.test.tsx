import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import ClinicLegalEntitiesIndex from '@/pages/platform/tenants/clinic-legal-entities/index';

const page = vi.hoisted(() => ({
    props: { translations: {}, direction: 'ltr' },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    usePage: () => page,
}));

describe('clinic legal entities', () => {
    it.each([
        ['ltr', {}, true],
        ['rtl', dari, true],
        ['rtl', pashto, false],
    ] as const)(
        'renders %s with status- and permission-limited actions',
        (direction, translations, canManage) => {
            page.props = { direction, translations };
            const clinic = { id: 1, name: 'Clinic', status: 'active' };
            const row = {
                id: 1,
                clinic_id: 1,
                clinic,
                country_code: 'AF',
                legal_name: 'Example Dental',
                registration_number: '000456',
                registered_at: '2026-05-04',
                has_tax_identifier: true,
                registration_status: 'draft' as const,
            };
            const html = renderToStaticMarkup(
                <ClinicLegalEntitiesIndex
                    clinics={[clinic]}
                    countries={[{ iso2: 'AF', english_name: 'Afghanistan' }]}
                    statuses={[
                        {
                            value: 'draft',
                            label: translate(translations, 'Draft'),
                        },
                        {
                            value: 'registered',
                            label: translate(translations, 'Registered'),
                        },
                        {
                            value: 'retired',
                            label: translate(translations, 'Retired'),
                        },
                    ]}
                    entities={{
                        data: [
                            row,
                            {
                                ...row,
                                id: 2,
                                registration_status: 'registered',
                            },
                            {
                                ...row,
                                id: 3,
                                has_tax_identifier: false,
                                registration_status: 'retired',
                            },
                        ],
                        current_page: 1,
                        last_page: 1,
                        from: 1,
                        to: 3,
                        total: 3,
                        per_page: 25,
                        prev_page_url: null,
                        next_page_url: null,
                    }}
                    filters={{
                        q: '',
                        clinic: '',
                        country: '',
                        status: '',
                        sort: 'legal_name',
                        dir: 'asc',
                        per_page: 25,
                    }}
                    canManage={canManage}
                />,
            );
            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain('000456');
            for (const label of [
                'Add legal entity',
                'Edit',
                'Register',
                'Retire',
            ]) {
                expect(
                    html.split(`${translate(translations, label)}</button>`)
                        .length - 1,
                ).toBe(canManage ? 1 : 0);
            }
            expect(
                html.split(`>${translate(translations, 'Yes')}</td>`).length -
                    1,
            ).toBe(2);
            expect(
                html.split(`>${translate(translations, 'No')}</td>`).length - 1,
            ).toBe(1);
            // The secret field lives only in the dialog, never in the list.
            expect(html).not.toContain('type="password"');
            expect(html).toContain(
                translate(translations, 'Tax identifier on file'),
            );
        },
    );
});

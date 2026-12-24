import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import TaxRegistrationsIndex from '@/pages/clinic/legal-entity-tax-registrations/index';

const page = vi.hoisted(() => ({
    props: { translations: {}, direction: 'ltr' },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    usePage: () => page,
}));

describe('legal entity tax registrations', () => {
    it.each([
        ['ltr', {}, true],
        ['rtl', dari, true],
        ['rtl', pashto, false],
    ] as const)(
        'renders %s with permission-limited actions',
        (direction, translations, canManage) => {
            page.props = { direction, translations };
            const clinic = { id: 1, name: 'Clinic', status: 'active' };
            const entity = {
                id: 2,
                clinic_id: 1,
                legal_name: 'Legal Entity',
                clinic,
                registration_status: 'registered' as const,
            };
            const record = {
                id: 4,
                legal_entity_id: 2,
                clinic_id: 1,
                legal_entity: entity,
                tax_type: 'vat',
                valid_from: '2020-01-01',
                valid_until: null,
            };
            const html = renderToStaticMarkup(
                <TaxRegistrationsIndex
                    clinic={clinic}
                    eligibleEntities={[entity]}
                    registrations={{
                        data: [
                            record,
                            { ...record, id: 5, valid_until: '2021-01-01' },
                        ],
                        current_page: 1,
                        last_page: 1,
                        from: 1,
                        to: 2,
                        total: 2,
                        per_page: 25,
                        prev_page_url: null,
                        next_page_url: null,
                    }}
                    filters={{
                        q: '',
                        status: '',
                        sort: 'valid_from',
                        dir: 'desc',
                        per_page: 25,
                    }}
                    abilities={{
                        view: true,
                        create: canManage,
                        update: canManage,
                    }}
                />,
            );
            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain('2020-01-01');
            expect(html).toContain('2021-01-01');
            for (const label of [
                'Add tax registration',
                'End tax registration',
            ]) {
                expect(
                    html.split(`${translate(translations, label)}</button>`)
                        .length - 1,
                ).toBe(canManage ? 1 : 0);
            }
            expect(html).not.toContain(translate(translations, 'Tax number'));
        },
    );
});

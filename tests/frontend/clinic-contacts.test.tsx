import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import ClinicContactsIndex from '@/pages/platform/tenants/clinic-contacts/index';

const page = vi.hoisted(() => ({
    props: { translations: {}, direction: 'ltr' },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    usePage: () => page,
}));

describe('clinic contacts', () => {
    it.each([
        ['ltr', {}, true],
        ['rtl', dari, true],
        ['rtl', pashto, false],
    ] as const)(
        'renders %s with permission-limited actions',
        (direction, translations, canManage) => {
            page.props = { direction, translations };
            const clinic = { id: 1, name: 'Open Clinic', status: 'active' };
            const closed = { id: 2, name: 'Closed Clinic', status: 'closed' };
            const first = {
                id: 1,
                clinic_id: 1,
                clinic,
                contact_type: 'phone',
                contact_value: '+93 70 123 4567',
                is_primary: true,
                is_public: true,
            };
            const second = {
                ...first,
                id: 2,
                clinic_id: 2,
                clinic: closed,
                is_public: false,
            };
            const html = renderToStaticMarkup(
                <ClinicContactsIndex
                    clinics={[clinic, closed]}
                    types={[
                        {
                            value: 'phone',
                            label: translate(translations, 'Phone'),
                        },
                    ]}
                    contacts={{
                        data: [first, second],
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
                        clinic: '',
                        type: '',
                        visibility: '',
                        sort: 'contact_type',
                        dir: 'asc',
                        per_page: 25,
                    }}
                    canManage={canManage}
                />,
            );
            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain('<bdi dir="ltr">+93 70 123 4567</bdi>');
            expect(html).toContain(translate(translations, 'Public contact'));
            expect(html).toContain(translate(translations, 'Private contact'));
            for (const label of ['Add contact', 'Edit', 'Remove']) {
                expect(
                    html.split(`${translate(translations, label)}</button>`)
                        .length - 1,
                ).toBe(canManage ? 1 : 0);
            }
        },
    );
});

describe('branch contacts', () => {
    it('keeps search and pagination in the selected branch context in Dari', () => {
        page.props = { direction: 'rtl', translations: dari };
        const url = '/platform/tenants/clinics/3/branches/7/contacts';
        const html = renderToStaticMarkup(
            <ClinicContactsIndex
                branch={{ id: 7, name: 'Branch Seven' }}
                branchContactsUrl={url}
                clinics={[{ id: 3, name: 'Clinic Three', status: 'active' }]}
                types={[]}
                contacts={{
                    data: [],
                    current_page: 2,
                    last_page: 2,
                    from: null,
                    to: null,
                    total: 2,
                    per_page: 25,
                    prev_page_url: url + '?visibility=private&page=1',
                    next_page_url: null,
                }}
                filters={{
                    q: '',
                    clinic: '',
                    type: '',
                    visibility: 'private',
                    sort: 'contact_type',
                    dir: 'asc',
                    per_page: 25,
                }}
                canManage={false}
            />,
        );
        expect(html).toContain('dir="rtl"');
        expect(html).toContain(dari['Branch contacts']);
        expect(html).toContain('Branch Seven');
        expect(html).toContain(`action="${url}"`);
        expect(html).toContain(`${url}?visibility=private&amp;page=1`);
        expect(html).not.toContain('name="clinic"');
        expect(html).not.toContain(`${dari['Add contact']}</button>`);
    });
});

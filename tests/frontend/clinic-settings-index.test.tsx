import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import ClinicSettingsIndex from '@/pages/platform/tenants/clinic-settings/index';

const page = vi.hoisted(() => ({
    props: { translations: {}, direction: 'ltr' },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    usePage: () => page,
    router: { get: vi.fn() },
}));

const clinic = (id: number, sharing: boolean) => ({
    id,
    code: `KBL-0${id}`,
    name: `Clinic ${id}`,
    status: 'active' as const,
    default_dental_numbering_code: id === 1 ? 'fdi' : 'universal',
    cross_branch_patient_access_enabled: sharing,
    patient_portal_enabled: false,
    online_booking_enabled: true,
});

const render = (data: ReturnType<typeof clinic>[], sharing = 'all') =>
    renderToStaticMarkup(
        <ClinicSettingsIndex
            clinics={{
                data,
                current_page: 1,
                last_page: 1,
                prev_page_url: null,
                next_page_url: null,
            }}
            filters={{
                q: '',
                status: 'all',
                facility_type: 'all',
                ownership_type: 'all',
                sort: 'name',
                dir: 'asc',
                per_page: 25,
                numbering: 'all',
                sharing,
            }}
            statuses={[{ value: 'active', label: 'Active' }]}
            numberingSystems={[
                { code: 'fdi', name: 'FDI (ISO 3950)', localized_name: null },
                { code: 'universal', name: 'Universal', localized_name: 'Uni' },
            ]}
        />,
    );

describe('clinic settings list', () => {
    it.each([
        ['ltr', {}],
        ['rtl', dari],
        ['rtl', pashto],
    ] as const)(
        'shows settings and filters in %s',
        (direction, translations) => {
            page.props = { direction, translations };
            const html = render([clinic(1, false), clinic(2, true)]);
            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain('name="numbering"');
            expect(html).toContain('name="sharing"');
            expect(html).toContain(
                translate(translations, 'Cross-branch patient access'),
            );
            expect(html).toContain(
                translate(translations, 'Default dental numbering system'),
            );
            expect(html).toContain('FDI (ISO 3950)');
            expect(html).toContain('Uni');
            expect(html).toContain(translate(translations, 'Yes'));
            expect(html).toContain(translate(translations, 'No'));
            expect(html).toContain('<bdi dir="ltr">KBL-01</bdi>');
        },
    );

    it('shows the empty state across all columns and keeps the chosen filter', () => {
        page.props = { direction: 'ltr', translations: {} };
        const html = render([], 'on');
        expect(html).toMatch(/colSpan="7"/i);
        expect(html).toContain('No clinics found.');
        expect(html).toMatch(/<option value="on" selected/);
    });
});

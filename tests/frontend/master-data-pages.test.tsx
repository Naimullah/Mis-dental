import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import AdministrativeAreas from '@/pages/platform/master-data/administrative-areas/index';
import Countries from '@/pages/platform/master-data/countries/index';
import Currencies from '@/pages/platform/master-data/currencies/index';
import IdentityDocumentTypes from '@/pages/platform/master-data/identity-document-types/index';
import LicenseTypes from '@/pages/platform/master-data/license-types/index';
import Locales from '@/pages/platform/master-data/locales/index';
import PublicHolidays from '@/pages/platform/master-data/public-holidays/index';
import TaxCodes from '@/pages/platform/master-data/tax-codes/index';
import ToothSurfaces from '@/pages/platform/master-data/tooth-surfaces/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn() },
    setLayoutProps: vi.fn(),
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        transform: vi.fn(),
    }),
    usePage: () => ({
        url: '/platform/master-data/countries',
        props: { errors: {} },
    }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: 'rtl',
        isRtl: true,
        locale: 'fa-AF',
        t: (message: string) => message,
    }),
}));

const page = <T,>(data: T[]) => ({
    data,
    current_page: 1,
    last_page: 1,
    per_page: 25,
    from: 1,
    to: data.length,
    total: data.length,
    prev_page_url: null,
    next_page_url: null,
    links: [],
});
const translations = {
    locales: [],
    canManage: false,
    values: {},
    displayNames: {},
};
const typeTranslations = { locales: [], translations: {}, localized: {} };
it('shows localized surfaces in RTL and limits actions to granted permissions', () => {
    const readOnly = renderToStaticMarkup(
        <ToothSurfaces surfaces={page([{ id: 1, code: 'M', name: 'Mesial', localized_name: 'مزیال' }])}
            filters={{}} create={false} update={false} locales={null} />,
    );
    expect(readOnly).toContain('dir="rtl"');
    expect(readOnly).toContain('مزیال');
    expect(readOnly).toContain('Mesial');
    expect(readOnly).not.toContain('Add surface');
    expect(readOnly).not.toContain('Edit');
    const empty = renderToStaticMarkup(
        <ToothSurfaces surfaces={page([])} filters={{}} create update locales={[]} />,
    );
    expect(empty).toContain('No tooth surfaces found.');
    expect(empty).toContain('Add surface');
});

const noExports = { xlsx: false, pdf: false };
const exports = { xlsx: true, pdf: true };
const listing = {
    q: '',
    country: 'AF',
    status: 'all',
    sort: 'name',
    dir: 'asc',
    per_page: 25,
};
const countries = [
    { iso2: 'AF', english_name: 'Afghanistan', is_active: true },
];

// The pages take different prop shapes; the fixtures are deliberately minimal.
/* eslint-disable @typescript-eslint/no-explicit-any */
const render = (Page: any, props: any) =>
    renderToStaticMarkup(<Page {...props} />);

const countryProps = {
    countries: page([
        {
            iso2: 'AF',
            iso3: 'AFG',
            english_name: 'Afghanistan',
            is_active: true,
        },
    ]),
    catalogTranslations: translations,
    exportsAvailable: noExports,
};

describe('P01 countries page', () => {
    it('hides every change and export action without the permission', () => {
        const html = render(Countries, { ...countryProps, canMutate: false });

        expect(html).toContain('Afghanistan');
        expect(html).toContain('dir="rtl"');
        for (const hidden of [
            'Add country',
            '>Edit<',
            'Deactivate',
            'Translations',
            'Export',
        ]) {
            expect(html).not.toContain(hidden);
        }
    });

    it('offers add, edit and status changes with the permission, still no export', () => {
        const html = render(Countries, { ...countryProps, canMutate: true });

        expect(html).toContain('Add country');
        expect(html).toContain('Edit');
        expect(html).toContain('Deactivate');
        expect(html).toContain('Translations');
        expect(html).not.toContain('Export');
    });
});

const pages: [string, any, any, string][] = [
    [
        'currencies',
        Currencies,
        {
            currencies: page([
                {
                    code: 'AFN',
                    english_name: 'Afghani',
                    symbol: '؋',
                    minor_units: 2,
                    is_active: true,
                },
            ]),
            catalogTranslations: translations,
            filters: { ...listing, sort: 'code' },
        },
        'Afghani',
    ],
    [
        'locales',
        Locales,
        {
            localeRows: page([
                {
                    code: 'fa-AF',
                    english_name: 'Dari',
                    native_name: 'دری',
                    text_direction: 'RTL',
                    default_calendar_code: null,
                    default_numbering_system_code: null,
                    is_active: true,
                },
            ]),
            filters: { ...listing, direction: 'all', sort: 'code' },
            catalog: [],
            calendars: [],
            numberingSystems: [],
        },
        'دری',
    ],
    [
        'administrative areas',
        AdministrativeAreas,
        {
            areas: page([
                {
                    id: 1,
                    country_code: 'AF',
                    parent_id: null,
                    level_code: 'province',
                    area_code: 'KBL',
                    canonical_name: 'Kabul',
                    display_name: null,
                    is_active: true,
                    children_count: 0,
                    translations: {},
                },
            ]),
            filters: { ...listing, parent: null, level: '' },
            countries,
            ancestors: [],
            abilities: {view: true, create: true, update: true, archive: true, restore: true, export: true},
            levels: ['province'],
            translationLocales: [],
        },
        'Kabul',
    ],
    [
        'license types',
        LicenseTypes,
        {
            licenseTypes: page([
                {
                    id: 1,
                    country_code: 'AF',
                    code: 'DENTAL',
                    name: 'Dental licence',
                    applies_to: 'practitioner',
                    is_active: true,
                },
            ]),
            translationData: typeTranslations,
            filters: { ...listing, applies_to: '' },
            countries,
            appliesToOptions: [
                { value: 'practitioner', label: 'Practitioner' },
            ],
        },
        'Dental licence',
    ],
    [
        'identity document types',
        IdentityDocumentTypes,
        {
            documentTypes: page([
                {
                    id: 1,
                    country_code: 'AF',
                    code: 'TAZKIRA',
                    name: 'Tazkira',
                    optional_format_regex: null,
                    is_active: true,
                },
            ]),
            translationData: typeTranslations,
            filters: listing,
            countries,
            patternMaxLength: 255,
        },
        'Tazkira',
    ],
    [
        'public holidays',
        PublicHolidays,
        {
            holidays: page([
                {
                    id: 1,
                    country_code: 'AF',
                    administrative_area_id: null,
                    administrative_area: null,
                    holiday_date: '2026-08-19',
                    name: 'Independence Day',
                    status: 'confirmed',
                },
            ]),
            filters: { ...listing, sort: 'holiday_date' },
            countries,
            areas: [],
        },
        'Independence Day',
    ],
    [
        'tax codes',
        TaxCodes,
        {
            taxCodes: page([
                {
                    id: 1,
                    country_code: 'AF',
                    code: 'VAT',
                    description: 'Value added tax',
                    rate_percent: '10.0000',
                    effective_from: '2026-01-01',
                    effective_to: null,
                },
            ]),
            translationData: typeTranslations,
            filters: { ...listing, sort: 'code', on: '' },
            today: '2026-11-30',
            countries,
        },
        'Value added tax',
    ],
];

describe.each(pages)('P01 %s page', (_name, Page, props, text) => {
    it('lists its records', () => {
        expect(
            render(Page, { ...props, exportsAvailable: noExports }),
        ).toContain(text);
    });

    it('offers translations only with the translation permission', () => {
        if (
            ['locales', 'administrative areas', 'public holidays'].includes(
                _name,
            )
        ) {
            return;
        }
        const base = { ...props, exportsAvailable: noExports };

        if (_name === 'identity document types') {
            const viewer = { ...base, abilities: { view: true, create: false, update: false } };
            const pageWith = (view: boolean) => render(Page, { ...viewer,
                translationData: { ...typeTranslations, abilities: { view } },
            });
            expect(pageWith(false)).not.toContain('>Translations<');
            expect(pageWith(true)).toContain('>Translations<');
            return;
        }

        if (_name === 'currencies') {
            expect(render(Page, base)).not.toContain('>Translations<');
        }
        expect(
            render(Page, { ...base, canManageTranslations: true }),
        ).toContain('Translations');
    });

    it('shows export links only when exports are available', () => {
        expect(
            render(Page, { ...props, exportsAvailable: noExports }),
        ).not.toContain('/export/');
        expect(render(Page, { ...props, exportsAvailable: exports })).toContain(
            '/export/',
        );
    });
});

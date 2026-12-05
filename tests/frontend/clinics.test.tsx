import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicsIndex from '@/pages/platform/tenants/clinics/index';
import type { ClinicRow } from '@/types/clinic';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    setLayoutProps: vi.fn(),
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        transform: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
    }),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

const draft: ClinicRow = {
    id: 1,
    code: 'KBL-SMILE',
    name: 'Smile Dental',
    short_name: 'Smile',
    facility_type: 'dental_clinic',
    ownership_type: 'private',
    status: 'draft',
    allowed_actions: ['activate', 'close'],
    default_locale_code: 'fa-AF',
    created_at: '2026-11-28T08:00:00+00:00',
    updated_at: null,
};
const closed: ClinicRow = {
    ...draft,
    id: 2,
    code: 'MZR-50',
    name: 'Mazar Dental',
    short_name: null,
    status: 'closed',
    allowed_actions: [],
};

function render(
    canManage: boolean,
    rows: ClinicRow[] = [draft, closed],
    canTranslate = false,
) {
    return renderToStaticMarkup(
        <ClinicsIndex
            clinics={{
                data: rows,
                current_page: 1,
                last_page: 1,
                from: rows.length ? 1 : null,
                to: rows.length || null,
                total: rows.length,
                per_page: 25,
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
            }}
            statusOptions={[
                { value: 'draft', label: 'Draft' },
                { value: 'active', label: 'Active' },
                { value: 'suspended', label: 'Suspended' },
                { value: 'closed', label: 'Closed' },
            ]}
            facilityTypeOptions={[
                { value: 'dental_clinic', label: 'Dental clinic' },
            ]}
            ownershipTypeOptions={[{ value: 'private', label: 'Private' }]}
            languageOptions={[{ code: 'fa-AF', name: 'دری' }]}
            canCreate={canManage}
            canUpdate={canManage}
            canTranslate={canTranslate}
            translationLocales={[
                {
                    code: 'fa-AF',
                    english_name: 'Dari',
                    native_name: 'دری',
                    is_active: true,
                },
            ]}
            exportsAvailable={{ xlsx: true, pdf: true }}
        />,
    );
}

describe('Clinics screen', () => {
    it('shows labels, allowed status actions and no edit for closed clinics', () => {
        const screen = render(true);

        expect(screen).toContain('KBL-SMILE');
        expect(screen).toContain('Dental clinic');
        expect(screen).toContain('دری');
        expect(screen).toContain('Add clinic');
        // Draft clinic: Activate and Close; closed clinic: none.
        expect(screen.match(/Activate<\/button>/g)?.length).toBe(1);
        expect(screen.match(/Close clinic<\/button>/g)?.length).toBe(1);
        expect(screen).not.toContain('Suspend</button>');
        // Edit for the draft only; View for both.
        expect(screen.match(/Edit<\/button>/g)?.length).toBe(1);
        expect(screen.match(/View<\/button>/g)?.length).toBe(2);
        expect(screen).toContain('/export/xlsx?');
    });

    it('is read-only without the manage permission', () => {
        const screen = render(false);

        expect(screen).not.toContain('Add clinic');
        expect(screen).not.toContain('Edit</button>');
        expect(screen).not.toContain('Activate</button>');
        expect(screen.match(/View<\/button>/g)?.length).toBe(2);
    });

    it('shows an empty state', () => {
        expect(render(true, [])).toContain('No clinics found.');
    });

    it('displays the localized name and offers translation editing independently', () => {
        const translated = { ...draft, localized_name: 'کلینیک لبخند' };
        const screen = render(false, [translated, closed], true);

        expect(screen).toContain('کلینیک لبخند');
        expect(screen.match(/Translations<\/button>/g)).toHaveLength(1);
        expect(screen).not.toContain('Edit</button>');
        expect(render(true, [translated])).not.toContain(
            'Translations</button>',
        );
    });
});

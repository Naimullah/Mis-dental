import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import BranchSettings from '@/pages/platform/tenants/clinics/branches/settings/show';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        isDirty: false,
    }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const inherited = {
    booking_buffer_minutes: 15,
    online_booking_enabled: true,
    room_conflict_checks: null,
    local_calendar_code: 'persian',
    invoice_due_days: null,
    print_template_id: null,
};
const props = {
    clinic: { name: 'Clinic' },
    branch: { name: 'Main' },
    branchSettingsUrl: '/branch/settings',
    inherited,
    overrides: {
        ...inherited,
        booking_buffer_minutes: 0,
        online_booking_enabled: false,
    },
    calendars: ['persian'],
    templates: [
        {
            id: 1,
            name: 'Clinic invoice',
            code: 'clinic-invoice',
            is_active: true,
        },
    ],
    canManage: true,
};

describe('branch settings', () => {
    it('renders in RTL and shows explicit zero and false alongside inherited values', () => {
        const html = renderToStaticMarkup(<BranchSettings {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('value="0"');
        expect(html).toContain('value="false" selected=""');
        expect(html).toContain('<bdi>15</bdi>');
        expect(html).toContain('Clinic invoice');
        expect(html).toContain('Add print template');
        expect(html).toContain('max="365"');
    });

    it('disables controls and hides save for viewers', () => {
        const html = renderToStaticMarkup(
            <BranchSettings {...props} canManage={false} />,
        );
        expect(html).toContain('<fieldset disabled=""');
        expect(html).not.toContain('>Save</button>');
        expect(html).not.toContain('Add print template');
        expect(html).toContain('role="note"');
    });
});

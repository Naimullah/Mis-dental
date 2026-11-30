import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import CrossBorderApprovals from '@/pages/platform/tenants/clinics/cross-border-approvals/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: Record<string, string>) => ({
        data,
        errors: {},
        processing: false,
    }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const url = '/platform/tenants/clinics/50/cross-border-approvals';
const row = {
    id: 1,
    source_country_code: 'AF',
    destination_country_code: 'PK',
    purpose: 'Referral',
    legal_basis_ref: 'POL-1',
    approval_status: 'pending' as const,
    requester_name: 'Submitter',
    approver_name: null,
    valid_from: '2040-02-01 00:00',
    valid_to: '2040-03-01 00:00',
    is_expired: false,
    is_own: false,
    created_at: '2040-01-01 00:00',
};
const props = {
    clinic: { id: 50, name: 'Clinic' },
    approvalsUrl: url,
    approvals: {
        data: [row],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: url + '?page=2',
    },
    filters: {
        q: '',
        status: '',
        validity: '',
        source: '',
        destination: '',
        sort: 'created_at',
        dir: 'desc',
        per_page: 20,
    },
    statuses: ['pending' as const],
    countries: [{ iso2: 'AF', english_name: 'Afghanistan', is_active: true }],
    canSubmit: true,
    canDecide: true,
    isOpen: true,
};
const render = (override = {}) =>
    renderToStaticMarkup(<CrossBorderApprovals {...props} {...override} />);

describe('cross-border approvals', () => {
    it('says approval enables nothing and offers decisions in RTL', () => {
        const html = render();
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('It does not enable any data sharing.');
        expect(html).toContain('>Approve<');
        expect(html).toContain('>Deny<');
        expect(html).toContain('href="' + url + '?page=2"');
    });

    it('offers no decision on your own or without permission', () => {
        const own = render({
            approvals: { ...props.approvals, data: [{ ...row, is_own: true }] },
        });
        expect(own).toContain('Another person must decide your request.');
        expect(own).not.toContain('>Approve<');
        const reader = render({ canDecide: false, canSubmit: false });
        expect(reader).not.toContain('>Deny<');
        expect(reader).not.toContain('New request');
    });

    it('does not offer approval of an expired request', () => {
        const html = render({
            approvals: {
                ...props.approvals,
                data: [{ ...row, is_expired: true }],
            },
        });
        expect(html).not.toContain('>Approve<');
        expect(html).toContain('>Deny<');
    });
});

// @vitest-environment happy-dom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import PatientBranchAccess from '@/pages/clinic/patients/branch-access';

const locale = vi.hoisted(() => ({
    value: 'en',
    direction: 'ltr',
    translations: {} as Record<string, string>,
}));
const visits = vi.hoisted(() => ({ patch: vi.fn(), post: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: visits,
    usePage: () => ({
        props: {
            locale: locale.value,
            direction: locale.direction,
            translations: locale.translations,
        },
    }),
}));

const base = '/clinic/patients/7/branch-access';
const props = {
    base,
    profile: '/clinic/patients/7',
    patientId: 7,
    destinations: [{ id: 8, name: 'North branch' }],
    purposes: { manual_approval: ['care'] },
    canRevokeById: true,
    filters: { status: 'revoked' },
    grants: {
        data: [
            {
                id: 11,
                branch_id: 8,
                branch: 'North branch',
                basis: 'manual_approval',
                purpose: 'care',
                status: 'revoked',
                grantedBy: 4,
                grantedAt: '2026-12-01T00:00:00Z',
                expiresAt: '2026-12-20T00:00:00Z',
                revokedBy: 5,
                revokedAt: '2026-12-10T00:00:00Z',
                canRevoke: false,
            },
        ],
        prev_page_url: null,
        next_page_url: '?page=2',
    },
};

describe('patient branch access', () => {
    it.each([
        ['en', 'ltr', 'Patient branch access'],
        ['fa-AF', 'rtl', 'دسترسی مریض در شعبه'],
        ['ps-AF', 'rtl', 'په څانګه کې د ناروغ لاسرسی'],
    ])('renders the grant workflow for %s', (language, direction, title) => {
        Object.assign(locale, {
            value: language,
            direction,
            translations: { 'Patient branch access': title },
        });
        const html = renderToStaticMarkup(
            <PatientBranchAccess
                {...props}
                errors={{ expires_at: 'Expiry is required.' }}
            />,
        );
        expect(html).toContain(`dir="${direction}"`);
        expect(html).toContain(title);
        expect(html).toContain('Expiry is required.');
        expect(html).toContain('North branch');
        expect(html).toContain('datetime-local');
        expect(html).toContain('Create fresh grant');
        expect(html).toContain('Revoked by');
        expect(html).toContain('?page=2');
    });

    it('hides write controls without authority and renders the empty state', () => {
        const html = renderToStaticMarkup(
            <PatientBranchAccess
                {...props}
                destinations={[]}
                canRevokeById={false}
                grants={{ ...props.grants, data: [] }}
            />,
        );
        expect(html).toContain('No branch grants found.');
        expect(html).not.toContain('Grant branch access');
        expect(html).not.toContain('Revoke by grant ID');
    });

    it('offers an authorized revocation action without submitting it on render', () => {
        const html = renderToStaticMarkup(
            <PatientBranchAccess
                {...props}
                grants={{
                    ...props.grants,
                    data: [
                        {
                            ...props.grants.data[0],
                            status: 'active',
                            canRevoke: true,
                        },
                    ],
                }}
            />,
        );
        expect(html).toContain('>Revoke</button>');
        expect(html).not.toContain('Confirm revocation');
        expect(html).not.toContain('Create fresh grant');
    });
});

it('confirms revocation and submits a fresh grant from history', () => {
    Object.assign(globalThis, { IS_REACT_ACT_ENVIRONMENT: true });
    const container = document.createElement('div');
    document.body.append(container);
    const root = createRoot(container);
    const button = (label: string) => {
        const match = [...document.querySelectorAll('button')].find(
            (element) => element.textContent === label,
        );
        if (!match) throw new Error(`Missing button: ${label}`);
        return match;
    };

    try {
        act(() =>
            root.render(
                <PatientBranchAccess
                    {...props}
                    grants={{
                        ...props.grants,
                        data: [
                            {
                                ...props.grants.data[0],
                                id: 12,
                                status: 'active',
                                canRevoke: true,
                            },
                            ...props.grants.data,
                        ],
                    }}
                />,
            ),
        );
        act(() => button('Revoke').click());
        expect(visits.patch).not.toHaveBeenCalled();
        act(() => button('Cancel').click());
        expect(visits.patch).not.toHaveBeenCalled();
        act(() => button('Revoke').click());
        visits.patch.mockImplementationOnce(
            (_url, _data, options: { onSuccess: () => void }) =>
                options.onSuccess(),
        );
        act(() => button('Confirm revocation').click());
        expect(visits.patch).toHaveBeenCalledWith(
            `${base}/12`,
            {},
            expect.any(Object),
        );

        const fresh = container.querySelector<HTMLAnchorElement>(
            'a[href="#new-grant"]',
        );
        if (!fresh) throw new Error('Missing fresh grant action');
        act(() => fresh.click());
        const form = container.querySelector<HTMLFormElement>('#new-grant');
        const expiry = form?.querySelector<HTMLInputElement>(
            'input[name="expires_at"]',
        );
        if (!form || !expiry) throw new Error('Missing grant form');
        expiry.value = '2026-12-20T10:00';
        act(() => {
            form.dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );
        });
        expect(visits.post).toHaveBeenCalledWith(
            base,
            {
                patient_id: 7,
                branch_id: '8',
                grant_basis: 'manual_approval',
                purpose: 'care',
                expires_at: new Date('2026-12-20T10:00')
                    .toISOString()
                    .replace('.000Z', 'Z'),
            },
            expect.any(Object),
        );
    } finally {
        act(() => root.unmount());
        container.remove();
        Object.assign(globalThis, { IS_REACT_ACT_ENVIRONMENT: false });
    }
});

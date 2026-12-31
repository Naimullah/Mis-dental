// @vitest-environment happy-dom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
import BranchRequests from '@/pages/clinic/patients/branch-requests';

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router,
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: {},
        processing: false,
    }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const row = {
    id: 7,
    patient_no: 'PT-000001',
    patient_name: 'Demo Patient',
    source: 'Main',
    destination: 'Second',
    destination_branch_id: 2,
    incoming: true,
    request_type: 'referral',
    purpose: 'second_opinion',
    reason: null,
    status: 'submitted',
    requested_by: 'Staff',
    reviewed_by: null,
    requested_at: '2040-01-01 00:00',
    expires_at: '2040-01-15 00:00',
    version: 3,
    actions: ['accept', 'reject'],
};
const props = {
    base: '/requests',
    branchName: 'Second',
    requests: {
        data: [row],
        current_page: 1,
        last_page: 1,
        prev_page_url: null,
        next_page_url: null,
    },
    filters: {},
    destinations: [{ id: 1, name: 'Main' }],
    types: ['referral', 'transfer'],
    purposes: ['consultation'],
    statuses: ['submitted'],
    canCreate: true,
    canSeeReason: false,
    sharingEnabled: true,
};
const mounted: (() => Promise<void>)[] = [];

async function render(override: Partial<typeof props> = {}) {
    const div = document.body.appendChild(document.createElement('div'));
    const root = createRoot(div);
    await act(async () =>
        root.render(<BranchRequests {...props} {...override} />),
    );
    mounted.push(async () => {
        await act(async () => root.unmount());
        div.remove();
    });

    return div;
}

const button = (div: HTMLElement, text: string) =>
    Array.from(div.querySelectorAll('button')).find(
        (element) => element.textContent === text,
    );

afterEach(async () => {
    for (const unmount of mounted.splice(0)) {
        await unmount();
    }

    vi.restoreAllMocks();
});

describe('patient branch requests', () => {
    it('shows one named button per allowed action and sends the version', async () => {
        window.confirm = vi.fn(() => true);
        const div = await render();

        expect(div.querySelector('[dir=rtl]')).not.toBeNull();
        expect(button(div, 'Accept')).toBeDefined();
        expect(button(div, 'Reject')).toBeDefined();
        expect(button(div, 'Complete')).toBeUndefined();
        expect(div.textContent).not.toContain('Reason (optional)');

        await act(async () => button(div, 'Accept')!.click());
        expect(router.patch.mock.calls[0].slice(0, 2)).toEqual([
            '/requests/7/accept',
            { version: 3 },
        ]);
        await act(async () => router.patch.mock.calls[0][2].onStart());
        expect(div.querySelector('[role=status]')?.textContent).toBe(
            'Loading…',
        );
        expect(button(div, 'Accept')!.disabled).toBe(true);
    });

    it('shows the empty state, the switched-off notice and no form without permission', async () => {
        const div = await render({
            requests: { ...props.requests, data: [] },
            canCreate: false,
            sharingEnabled: false,
        });

        expect(div.textContent).toContain('No branch requests found.');
        expect(div.textContent).toContain(
            'Cross-branch patient access is turned off for this clinic.',
        );
        expect(div.textContent).not.toContain('New request');
    });
});

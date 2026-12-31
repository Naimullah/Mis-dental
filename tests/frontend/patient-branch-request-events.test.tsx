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
    canViewEvents: true,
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
    vi.unstubAllGlobals();
});

const entry = { id: 21, event_type: 'expired', from_status: 'submitted', to_status: 'expired', actor_user_id: 8, occurred_at: '2026-12-31 10:00:00' };
const page = { data: [entry], current_page: 1, last_page: 2, partial: false };
const click = async (div: HTMLElement, label: string) => {
    await act(async () => button(div, label)!.click());
};

describe('branch request history', () => {
    it('only offers history with an explicit grant', async () => {
        const div = await render({ canViewEvents: false });
        expect(button(div, 'Request history')).toBeUndefined();
    });

    it('opens the read-only RTL timeline, filters and keeps the filters when paging', async () => {
        const read = vi.fn().mockResolvedValueOnce(Response.json(page)).mockResolvedValueOnce(Response.json(page))
            .mockResolvedValueOnce(Response.json({ ...page, current_page: 2, data: [], partial: true }));
        vi.stubGlobal('fetch', read);
        const div = await render();
        await click(div, 'Request history');
        expect(read.mock.calls[0][0]).toBe('/requests/7/events?page=1');
        const panel = div.querySelector('section[aria-busy]')!;
        expect(panel.getAttribute('dir')).toBe('rtl');
        expect(panel.querySelector('li')?.textContent).toContain('Expiry check triggered by user #8');
        expect(panel.querySelector('li')?.textContent).toContain('Submitted ← Expired');
        panel.querySelector<HTMLSelectElement>('[name=event]')!.value = 'expired';
        await click(div, 'Filter history');
        await click(panel as HTMLElement, 'Next');
        expect(read.mock.calls[2][0]).toBe('/requests/7/events?event=expired&page=2');
        expect(div.textContent).toContain('Earlier request history is unavailable.');
        expect(div.textContent).toContain('No matching request events.');
        expect(panel.querySelector('li button')).toBeNull();
        await click(div, 'Close');
        expect(div.querySelector('section[aria-busy]')).toBeNull();
    });

    it('shows validation, supports retry and hides data after denial', async () => {
        const read = vi.fn().mockResolvedValueOnce(Response.json({}, { status: 422 }))
            .mockResolvedValueOnce(Response.json(page)).mockResolvedValueOnce(Response.json({}, { status: 403 }));
        vi.stubGlobal('fetch', read);
        const div = await render();
        await click(div, 'Request history');
        expect(div.textContent).toContain('Check the history filters and date range.');
        await click(div, 'Filter history');
        expect(div.textContent).toContain('2026-12-31 10:00:00');
        await click(div, 'Filter history');
        expect(div.textContent).toContain('Access denied');
        expect(div.textContent).not.toContain('2026-12-31 10:00:00');
    });

    it('cancels the outstanding request when closed', async () => {
        const read = vi.fn(() => new Promise(() => {}));
        vi.stubGlobal('fetch', read);
        const div = await render();
        await click(div, 'Request history');
        expect(div.textContent).toContain('Loading…');
        await click(div, 'Close');
        expect(vi.mocked(fetch).mock.calls[0][1]?.signal?.aborted).toBe(true);
    });
});

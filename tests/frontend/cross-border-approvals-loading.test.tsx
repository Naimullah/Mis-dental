// @vitest-environment happy-dom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { expect, it, vi } from 'vitest';
import CrossBorderApprovals from '@/pages/platform/tenants/clinics/cross-border-approvals/index';

const get = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get, patch: vi.fn() },
    useForm: (data: Record<string, string>) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

it('shows a loading status while the list is being fetched', async () => {
    const div = document.body.appendChild(document.createElement('div'));
    const root = createRoot(div);
    await act(async () =>
        root.render(
            <CrossBorderApprovals
                clinic={{ id: 50, name: 'Clinic' }}
                approvalsUrl="/approvals"
                approvals={{ data: [], current_page: 1, last_page: 1, prev_page_url: null, next_page_url: null } as never}
                filters={{ q: '', status: '', validity: '', source: '', destination: '', sort: 'created_at', dir: 'desc', per_page: 20 }}
                statuses={['pending']}
                countries={[]}
                canSubmit={false}
                canDecide={false}
                isOpen
            />,
        ),
    );
    expect(div.textContent).not.toContain('Loading…');

    await act(async () => {
        Array.from(div.querySelectorAll('button')).find((b) => b.textContent === 'Valid from')!.click();
    });
    const visit = get.mock.calls[0][2];
    await act(async () => visit.onStart());
    expect(div.querySelector('[role=status]')?.textContent).toBe('Loading…');
    await act(async () => visit.onFinish());
    expect(div.querySelector('[role=status]')).toBeNull();

    await act(async () => root.unmount());
    div.remove();
});

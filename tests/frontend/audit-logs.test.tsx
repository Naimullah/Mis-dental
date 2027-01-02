// @vitest-environment happy-dom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { describe, expect, it, vi } from 'vitest';
import ClinicAuditLogs from '@/pages/clinic/audit-logs/index';
import AuditLogs from '@/pages/platform/security/audit-logs/index';

const get = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        Head: () => null,
        Link: 'a',
        useForm: (initial: Record<string, string>) => {
            const [data, setData] = useState(initial);

            return {
                data,
                errors: {},
                processing: false,
                setData: (key: string, value: string) =>
                    setData((current) => ({ ...current, [key]: value })),
                get: (url: string) => get(url, data),
            };
        },
    };
});
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ locale: 'en', t: (message: string) => message }),
}));

const logs = {
    current_page: 1,
    last_page: 1,
    prev_page_url: null,
    next_page_url: null,
    data: [
        {
            id: '1',
            occurred_at: '2027-01-02T08:00:00+00:00',
            actor_id: 7,
            action: 'test.event',
            entity_type: 'test',
            entity_id: '3',
            clinic_id: 50,
            branch_id: 4,
            result: 'success' as const,
            source: 'web',
            integrity_valid: true,
        },
    ],
} as never;

async function render(node: React.ReactElement) {
    Object.assign(globalThis, { IS_REACT_ACT_ENVIRONMENT: true });
    const div = document.createElement('div');
    const root = createRoot(div);
    await act(async () => root.render(node));

    return { div, root };
}

const headers = (div: HTMLElement) =>
    [...div.querySelectorAll('th')].map((cell) => cell.textContent);

describe('audit timelines', () => {
    it('names the branch and hides the clinic column for a clinic', async () => {
        const { div, root } = await render(
            <ClinicAuditLogs
                logs={logs}
                filters={{ branch_id: '4' }}
                actions={['test.event']}
                clinic={{ id: 50, code: 'C50', name: 'Clinic' }}
                branches={[{ id: 4, code: 'MAIN', name: 'Main branch' }]}
            />,
        );
        expect(headers(div)).toContain('Branch');
        expect(headers(div)).not.toContain('Clinic');
        expect(div.querySelector('tbody')!.textContent).toContain(
            'MAIN · Main branch',
        );
        await act(async () => div.querySelector('form')!.requestSubmit());
        expect(get).toHaveBeenLastCalledWith(
            '/clinic/50/audit-logs',
            expect.objectContaining({ branch_id: '4' }),
        );
        await act(async () => root.unmount());
    });

    it('shows clinic and branch ids on the platform', async () => {
        const { div, root } = await render(
            <AuditLogs logs={logs} filters={{}} actions={[]} />,
        );
        expect(headers(div)).toEqual(
            expect.arrayContaining(['Clinic', 'Branch']),
        );
        expect(div.textContent).toContain('Branch ID');
        await act(async () => div.querySelector('form')!.requestSubmit());
        expect(get).toHaveBeenLastCalledWith(
            '/platform/security/audit-logs',
            expect.anything(),
        );
        await act(async () => root.unmount());
    });
});

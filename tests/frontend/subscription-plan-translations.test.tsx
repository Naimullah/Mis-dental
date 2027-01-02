// @vitest-environment happy-dom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { describe, expect, it, vi } from 'vitest';
import PlanTranslations from '@/pages/platform/subscription-plans/translations';

const router = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router,
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

describe('plan translations', () => {
    it('shows a loading state while the list is filtered', async () => {
        Object.assign(globalThis, { IS_REACT_ACT_ENVIRONMENT: true });
        const div = document.createElement('div');
        const root = createRoot(div);
        await act(async () =>
            root.render(
                <PlanTranslations
                    plan={{ id: 1, code: 'BASIC', name: 'Basic' }}
                    filters={{
                        q: null,
                        locale: null,
                        sort: 'locale_code',
                        direction: 'asc',
                    }}
                    translations={{
                        data: [],
                        prev_page_url: null,
                        next_page_url: null,
                    }}
                    locales={[]}
                    canManage={false}
                    isRetired={false}
                />,
            ),
        );
        await act(async () => div.querySelector('form')!.requestSubmit());
        const visit = router.get.mock.calls[0][2];
        await act(async () => visit.onStart());
        expect(div.textContent).toContain('Loading…');
        await act(async () => visit.onFinish());
        expect(div.textContent).not.toContain('Loading…');
        await act(async () => root.unmount());
    });
});

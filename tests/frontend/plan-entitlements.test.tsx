import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import PlanEntitlements from '@/pages/platform/subscription-plans/entitlements/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const props = {
    plan: { id: 1, code: 'CORE', name: 'Core' },
    filters: { q: null, state: null, sort: 'feature_code', direction: 'asc' },
    features: {
        fixture_quota: { label: 'Fixture quota', quota: true },
        fixture_other: { label: 'Other quota', quota: true },
    },
    entitlements: {
        data: [
            {
                id: 1,
                feature_code: 'fixture_quota',
                enabled: true,
                limit_value: 0,
            },
            {
                id: 2,
                feature_code: 'fixture_other',
                enabled: true,
                limit_value: null,
            },
        ],
        next_page_url: null,
        prev_page_url: null,
    },
    canManage: false,
};

describe('plan entitlements', () => {
    it('labels zero and unlimited distinctly in RTL', () => {
        const html = renderToStaticMarkup(<PlanEntitlements {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('>0</td>');
        expect(html).toContain('>Unlimited</td>');
        expect(html).not.toContain('id="entitlement-editor"');
    });

    it('shows the editor only for approved features when management is allowed', () => {
        expect(
            renderToStaticMarkup(<PlanEntitlements {...props} canManage />),
        ).toContain('id="entitlement-editor"');
        const empty = renderToStaticMarkup(
            <PlanEntitlements {...props} canManage features={{}} />,
        );
        expect(empty).toContain('No plan features have been approved.');
        expect(empty).not.toContain('id="entitlement-editor"');
    });
});

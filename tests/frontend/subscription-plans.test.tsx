import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import SubscriptionPlans from '@/pages/platform/subscription-plans/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const props = {
    filters: { q: null, status: null, sort: 'code', direction: 'asc' },
    plans: {
        data: [
            { id: 1, code: 'CORE', name: 'Core', status: 'draft' as const },
            {
                id: 2,
                code: 'LEGACY',
                name: 'Legacy',
                status: 'retired' as const,
            },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/platform/subscription-plans?page=2',
    },
    canEdit: false,
    canChangeStatus: false,
};

describe('subscription plan catalog', () => {
    it('shows catalog statuses, filters and pagination in RTL', () => {
        const html = renderToStaticMarkup(<SubscriptionPlans {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('LEGACY');
        expect(html).toContain('Retired');
        expect(html).toContain('Apply filters');
        expect(html).toContain('href="/platform/subscription-plans?page=2"');
        expect(html).not.toContain('>Activate</button>');
    });

    it('shows separate edit and lifecycle controls and preserves retired plans', () => {
        const editor = renderToStaticMarkup(
            <SubscriptionPlans {...props} canEdit />,
        );
        expect(editor).toContain('Add plan');
        expect(editor).toContain('maxLength="40"');
        expect(editor).toContain('maxLength="180"');
        expect(editor.match(/>Rename plan</g)).toHaveLength(1);
        expect(editor).not.toContain('>Activate</button>');
        const manager = renderToStaticMarkup(
            <SubscriptionPlans {...props} canChangeStatus />,
        );
        expect(manager).not.toContain('Add plan');
        expect(manager.match(/>Activate</g)).toHaveLength(1);
        expect(manager.match(/>Retire</g)).toHaveLength(1);
    });
});

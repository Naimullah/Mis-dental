import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import PlanTranslations from '@/pages/platform/subscription-plans/translations';
import SubscriptionEvents from '@/pages/platform/tenants/clinics/subscriptions/events';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

describe('subscription history', () => {
    it('is a read only list in RTL', () => {
        const html = renderToStaticMarkup(
            <SubscriptionEvents
                clinic={{ id: 50, name: 'Clinic' }}
                plan={{ code: 'START', name: 'Start' }}
                subscriptionsUrl="/subscriptions"
                eventsUrl="/subscriptions/1/events"
                filters={{
                    type: null,
                    from: null,
                    to: null,
                    sort: 'occurred_at',
                    direction: 'desc',
                }}
                events={{
                    data: [
                        {
                            id: 1,
                            event_type: 'cancelled',
                            old_status: 'confirmed',
                            new_status: 'cancelled',
                            reason: 'Mistake',
                            occurred_at: '2030-01-01 00:00',
                            actor_name: 'Owner',
                        },
                    ],
                    prev_page_url: null,
                    next_page_url: '/next',
                }}
            />,
        );
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Mistake');
        expect(html).toContain('href="/next"');
        expect(html).not.toContain('>Edit<');
        expect(html).not.toContain('>Remove<');
    });
});

describe('subscription statuses', () => {
    it('labels every stored status and shows an unknown one as it is', () => {
        const stored = [
            'trial',
            'active',
            'grace',
            'read_only',
            'expired',
            'cancelled',
            'confirmed',
            'brand_new',
        ];
        const html = renderToStaticMarkup(
            <SubscriptionEvents
                clinic={{ id: 50, name: 'Clinic' }}
                plan={{ code: 'START', name: 'Start' }}
                subscriptionsUrl="/subscriptions"
                eventsUrl="/subscriptions/1/events"
                filters={{
                    type: null,
                    from: null,
                    to: null,
                    sort: 'occurred_at',
                    direction: 'desc',
                }}
                events={{
                    data: stored.map((value, index) => ({
                        id: index + 1,
                        event_type: 'renewal_changed' as const,
                        old_status: value,
                        new_status: value,
                        reason: null,
                        occurred_at: '2030-01-01 00:00',
                        actor_name: 'Owner',
                    })),
                    prev_page_url: null,
                    next_page_url: null,
                }}
            />,
        );
        for (const label of [
            'Trial',
            'Active',
            'Grace',
            'Read only',
            'Expired',
            'Cancelled',
            'Confirmed',
            'brand_new',
        ]) {
            expect(html).toContain('>' + label + '</td>');
        }
    });
});

describe('plan translations', () => {
    const props = {
        plan: { id: 1, code: 'BASIC', name: 'Basic' },
        filters: {
            q: null,
            locale: null,
            sort: 'locale_code',
            direction: 'asc',
        },
        translations: {
            data: [
                {
                    locale_code: 'fa-AF',
                    display_name: 'پایه',
                    public_description: null,
                },
            ],
            prev_page_url: null,
            next_page_url: null,
        },
        locales: [
            {
                code: 'fa-AF',
                english_name: 'Dari',
                text_direction: 'RTL',
                is_active: true,
            },
        ],
        canManage: true,
        isRetired: false,
    };

    it('lets a manager edit and is read only otherwise', () => {
        const manager = renderToStaticMarkup(<PlanTranslations {...props} />);
        expect(manager).toContain('پایه');
        expect(manager).toContain('>Remove<');
        const retired = renderToStaticMarkup(
            <PlanTranslations {...props} canManage={false} isRetired />,
        );
        expect(retired).toContain('This plan is retired');
        expect(retired).not.toContain('>Remove<');
    });
});

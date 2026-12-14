import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import GettingStarted from '@/pages/getting-started';
import type { GuideStep } from '@/types/tutorial';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { post: vi.fn(), delete: vi.fn() },
    setLayoutProps: vi.fn(),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        t: (message: string, params: Record<string, string | number> = {}) =>
            Object.entries(params).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
    }),
}));

const steps: GuideStep[] = [
    {
        step_code: 'welcome',
        title: 'Welcome',
        description: 'Start here.',
        locale_code: 'en',
        completed_at: '2026-11-28T08:00:00+00:00',
    },
    {
        step_code: 'profile',
        title: 'پروفایل',
        description: 'سطر اول\nسطر دوم',
        locale_code: 'fa-AF',
        completed_at: null,
    },
];

describe('Getting started page', () => {
    it('shows progress and a toggle per step', () => {
        const screen = renderToStaticMarkup(
            <GettingStarted steps={steps} canTrack />,
        );

        expect(screen).toContain('1 of 2 steps done');
        expect(screen).toContain('aria-valuenow="50"');
        expect(screen).toContain('Mark as not done');
        expect(screen).toContain('Mark as done');
        expect(screen).toContain('lang="fa-AF"');
        expect(screen).toContain('پروفایل');
    });

    it('hides the toggles when progress cannot be recorded', () => {
        const screen = renderToStaticMarkup(
            <GettingStarted steps={steps} canTrack={false} />,
        );

        expect(screen).toContain('Welcome');
        expect(screen).not.toContain('Mark as');
    });

    it('shows an empty state', () => {
        expect(
            renderToStaticMarkup(<GettingStarted steps={[]} canTrack />),
        ).toContain('There are no steps for you yet.');
    });
});

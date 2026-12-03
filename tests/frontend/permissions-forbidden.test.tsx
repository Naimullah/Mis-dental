import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import Forbidden from '@/pages/errors/forbidden';

vi.mock('@inertiajs/react', () => ({ Head: () => null, Link: 'a' }));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

describe('access denied page', () => {
    it('announces the refusal right to left and links back', () => {
        const html = renderToStaticMarkup(<Forbidden />);

        expect(html).toContain('dir="rtl"');
        expect(html).toContain('role="alert"');
        expect(html).toContain('You do not have access to this page.');
        expect(html).toContain('href="/dashboard"');
    });
});

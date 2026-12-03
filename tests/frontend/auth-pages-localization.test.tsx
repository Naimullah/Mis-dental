import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ForgotPassword from '@/pages/auth/forgot-password';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    Form: ({ children }: { children: (state: object) => React.ReactNode }) => (
        <form>{children({ processing: false, errors: {} })}</form>
    ),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => `[${message}]` }),
}));
vi.mock('@/routes', () => ({ login: () => '/login' }));
vi.mock('@/routes/password', () => ({ email: { form: () => ({}) } }));

describe('auth pages', () => {
    it('routes the forgot password labels through translation', () => {
        const html = renderToStaticMarkup(<ForgotPassword />);

        expect(html).toContain('[Email address]');
        expect(html).toContain('[Email password reset link]');
        expect(html).toContain('[Or, return to]');
    });
});

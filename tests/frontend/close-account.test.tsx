import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import CloseAccount from '@/components/close-account';

const page = vi.hoisted(() => ({ translations: {} as Record<string, string> }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: page }),
    Form: ({ children }: { children: (state: object) => ReactNode }) => (
        <form>
            {children({
                processing: false,
                errors: {},
                resetAndClearErrors: vi.fn(),
            })}
        </form>
    ),
}));

vi.mock('@/components/ui/dialog', () => {
    const renderChildren = ({ children }: { children: ReactNode }) => (
        <>{children}</>
    );
    return {
        Dialog: renderChildren,
        DialogClose: renderChildren,
        DialogContent: renderChildren,
        DialogDescription: renderChildren,
        DialogFooter: renderChildren,
        DialogTitle: renderChildren,
        DialogTrigger: renderChildren,
    };
});

describe('self-service account closure', () => {
    it.each([
        [
            'English',
            {},
            'Close Account',
            'Close your account?',
            'Password',
            'Show password',
        ],
        [
            'Dari',
            dari,
            'بستن حساب',
            'حساب خود را می‌بندید؟',
            'رمز عبور',
            'نمایش رمز عبور',
        ],
        [
            'Pashto',
            pashto,
            'حساب بند کړئ',
            'خپل حساب بندوئ؟',
            'پټنوم',
            'پټنوم وښایئ',
        ],
    ] as const)(
        'renders the %s account closure form',
        (_language, translations, title, prompt, password, reveal) => {
            page.translations = translations;
            const html = renderToStaticMarkup(<CloseAccount />);

            expect(html).toContain(title);
            expect(html).toContain(prompt);
            expect(html).toContain(`placeholder="${password}"`);
            expect(html).toContain(`aria-label="${reveal}"`);
            expect(html).toMatch(/autocomplete="current-password"/i);
        },
    );
});

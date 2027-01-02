// @vitest-environment happy-dom
import { router } from '@inertiajs/react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { expect, it, vi } from 'vitest';
import { CatalogTranslationsDialog } from '@/components/catalog-translations-dialog';
import { TypeTranslationsDialog } from '@/components/type-translations-dialog';

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (key: string) => key }),
}));

const locales = ['en', 'fa-AF', 'ps-AF'].map((code) => ({
    code,
    english_name: code,
    native_name: code,
    text_direction: code === 'en' ? 'LTR' : 'RTL',
}));

function edit(input: HTMLInputElement, value: string) {
    act(() => {
        Object.getOwnPropertyDescriptor(
            HTMLInputElement.prototype,
            'value',
        )!.set!.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

it.each([
    ['countries', 160, true],
    ['currencies', 120, true],
    ['license-types', 180, false],
    ['tax-codes', 140, false],
] as const)(
    'retains failed edits and submits only changed locales for %s',
    async (catalog, maxLength, simple) => {
        const put = vi.spyOn(router, 'put').mockImplementation(() => {});
        const root = createRoot(document.createElement('div'));
        const onClose = vi.fn();
        const props = { url: '/' + catalog, maxLength, onClose };
        try {
            await act(async () =>
                root.render(
                    simple ? (
                        <CatalogTranslationsDialog
                            {...props}
                            name="Name"
                            code="X"
                            data={{
                                locales,
                                names: {
                                    X: { en: 'Original', 'fa-AF': 'Old' },
                                },
                                displayNames: {},
                            }}
                        />
                    ) : (
                        <TypeTranslationsDialog
                            {...props}
                            type={{ id: 1, code: 'X', name: 'Name' }}
                            data={{
                                locales,
                                localized: {},
                                translations: {
                                    1: {
                                        en: {
                                            display_name: 'Original',
                                            help_text: null,
                                        },
                                        'fa-AF': {
                                            display_name: 'Old',
                                            help_text: null,
                                        },
                                    },
                                },
                            }}
                        />
                    ),
                ),
            );
            const inputs = document.querySelectorAll('input');
            expect(Array.from(inputs, (input) => input.dir)).toEqual([
                'ltr',
                'rtl',
                'rtl',
            ]);
            const save = document.querySelector<HTMLButtonElement>(
                'button[type=submit]',
            )!;
            expect(save.disabled).toBe(true);
            edit(inputs[1], 'Edited');
            act(() => save.click());
            const entry = (value: string) =>
                simple ? value : { display_name: value, help_text: '' };
            expect(put.mock.calls[0][1]).toEqual({
                expected: { 'fa-AF': simple ? 'Old' : {display_name:'Old',help_text:null} },
                translations: { 'fa-AF': entry('Edited') },
            });
            const key = simple
                ? 'translations.fa-AF'
                : 'translations.fa-AF.display_name';
            await act(async () => {
                await put.mock.calls[0][2]?.onError?.({
                    [key]: 'Invalid name',
                });
            });
            await new Promise((resolve) => requestAnimationFrame(resolve));
            expect(document.activeElement).toBe(inputs[1]);
            expect(inputs[1].value).toBe('Edited');
            expect(document.querySelector('[role=alert]')?.textContent).toBe(
                'Invalid name',
            );
            expect(onClose).not.toHaveBeenCalled();
            edit(inputs[1], '');
            edit(inputs[2], 'New');
            act(() => save.click());
            expect(put.mock.calls[1][1]).toEqual({
                expected: { 'fa-AF': simple ? 'Old' : {display_name:'Old',help_text:null}, 'ps-AF':simple?'':{} },
                translations: { 'fa-AF': entry(''), 'ps-AF': entry('New') },
            });
            await act(async () => {
                await put.mock.calls[1][2]?.onSuccess?.({} as never);
            });
            expect(onClose).toHaveBeenCalledTimes(1);
        } finally {
            act(() => root.unmount());
            put.mockRestore();
        }
    },
);

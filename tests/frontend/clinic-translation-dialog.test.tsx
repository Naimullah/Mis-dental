// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import { ClinicTranslationDialog } from '@/components/clinics/clinic-translation-dialog';
import type { ClinicRow } from '@/types/clinic';

const inertia = vi.hoisted(() => ({
    put: vi.fn(),
    delete: vi.fn(),
    setData: vi.fn(),
}));
vi.mock('@inertiajs/react', () => ({
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: {} as Record<string, string>,
        processing: false,
        setData: inertia.setData,
        clearErrors: vi.fn(),
        put: inertia.put,
        delete: inertia.delete,
    }),
}));

const lang = vi.hoisted(() => ({
    messages: {} as Record<string, string>,
    direction: 'ltr',
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: lang.direction,
        t: (key: string) => lang.messages[key] ?? key,
    }),
}));

const locales = [
    {
        code: 'fa-AF',
        english_name: 'Dari',
        native_name: 'دری',
        is_active: true,
    },
    {
        code: 'ps-AF',
        english_name: 'Pashto',
        native_name: 'پښتو',
        is_active: true,
    },
    {
        code: 'en',
        english_name: 'English',
        native_name: null,
        is_active: false,
    },
];
const clinic = {
    id: 50,
    name: 'Smile Dental',
    translations: [
        {
            locale_code: 'fa-AF',
            display_name: 'دندان‌پزشکی',
            public_description: 'توضیح',
        },
        {
            locale_code: 'en',
            display_name: 'Old English',
            public_description: null,
        },
    ],
} as unknown as ClinicRow;

const roots: (() => void)[] = [];

function mount(target: ClinicRow = clinic, close = vi.fn()) {
    const div = document.createElement('div');
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <ClinicTranslationDialog
                clinic={target}
                locales={locales}
                close={close}
            />,
        ),
    );

    return close;
}

function click(element: Element | null) {
    act(() => {
        (element as HTMLElement).click();
    });
}

function button(label: string) {
    return (
        [...document.body.querySelectorAll('button')].find(
            (candidate) => candidate.textContent === label,
        ) ?? null
    );
}

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = '';
    lang.messages = {};
    lang.direction = 'ltr';
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

describe('clinic translation dialog', () => {
    it('opens on the first language with its saved texts and a remove button', () => {
        mount();

        const select = document.body.querySelector(
            'select',
        ) as HTMLSelectElement;
        const fields = document.body.querySelectorAll('input, textarea');
        expect(select.value).toBe('fa-AF');
        expect([...select.options].map((option) => option.textContent)).toEqual(
            ['دری (fa-AF)', 'پښتو (ps-AF)', 'English (en)'],
        );
        expect((fields[0] as HTMLInputElement).value).toBe('دندان‌پزشکی');
        expect((fields[1] as HTMLTextAreaElement).value).toBe('توضیح');
        expect(document.body.textContent).toContain('Smile Dental');
        expect(button('Remove')).not.toBeNull();
        expect(button('Save')?.hasAttribute('disabled')).toBe(false);
    });

    it('saves to the clinic and language address and closes on success', () => {
        const close = mount();

        act(() => {
            document.body
                .querySelector('form')
                ?.dispatchEvent(
                    new Event('submit', { bubbles: true, cancelable: true }),
                );
        });

        expect(inertia.put).toHaveBeenCalledTimes(1);
        const [url, options] = inertia.put.mock.calls[0];
        expect(url).toBe('/platform/tenants/clinics/50/translations/fa-AF');
        options.onSuccess();
        expect(close).toHaveBeenCalledTimes(1);
    });

    it('asks before removing and removes only on yes', () => {
        const close = mount();
        const confirm = vi
            .fn()
            .mockReturnValueOnce(false)
            .mockReturnValueOnce(true);
        vi.stubGlobal('confirm', confirm);

        click(button('Remove'));
        expect(inertia.delete).not.toHaveBeenCalled();
        click(button('Remove'));
        expect(inertia.delete).toHaveBeenCalledTimes(1);
        expect(inertia.delete.mock.calls[0][0]).toBe(
            '/platform/tenants/clinics/50/translations/fa-AF',
        );
        inertia.delete.mock.calls[0][1].onSuccess();
        expect(close).toHaveBeenCalledTimes(1);
    });

    it('switching language loads that languages texts and hides remove when none are saved', () => {
        mount();
        const select = document.body.querySelector(
            'select',
        ) as HTMLSelectElement;

        act(() => {
            select.value = 'ps-AF';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });

        expect(inertia.setData).toHaveBeenCalledWith({
            display_name: '',
            public_description: '',
        });
        expect(button('Remove')).toBeNull();
    });

    it('does not let a disabled language be saved, only removed', () => {
        mount();
        const select = document.body.querySelector(
            'select',
        ) as HTMLSelectElement;

        act(() => {
            select.value = 'en';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        act(() => {
            document.body
                .querySelector('form')
                ?.dispatchEvent(
                    new Event('submit', { bubbles: true, cancelable: true }),
                );
        });

        expect(button('Save')?.hasAttribute('disabled')).toBe(true);
        expect(
            document.body.querySelector('input')?.hasAttribute('disabled'),
        ).toBe(true);
        expect(button('Remove')).not.toBeNull();
        expect(inertia.put).not.toHaveBeenCalled();
    });

    it.each([
        ['fa-AF', 'rtl'],
        ['ps-AF', 'rtl'],
    ])(
        'shows %s labels from the language file, right to left',
        (code, direction) => {
            const messages = JSON.parse(
                readFileSync(`lang/${code}.json`, 'utf8'),
            ) as Record<string, string>;
            lang.messages = messages;
            lang.direction = direction;

            mount();

            const text = document.body.textContent ?? '';
            for (const key of [
                'Translations',
                'Language',
                'Display name',
                'Public description',
                'Remove',
                'Save',
            ]) {
                expect(
                    messages[key],
                    `${code} is missing "${key}"`,
                ).toBeTruthy();
                expect(text).toContain(messages[key]);
            }
            expect(messages['Remove this translation?']).toBeTruthy();
            expect(
                document.body
                    .querySelector('[role="dialog"]')
                    ?.getAttribute('dir'),
            ).toBe('rtl');
        },
    );
});

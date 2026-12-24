// @vitest-environment happy-dom
import { router } from '@inertiajs/react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { AreaFormDialog } from '@/components/administrative-areas/area-form-dialog';
import { translate } from '@/lib/i18n';
import type { TranslationLocale } from '@/types/administrative-area';

const page = vi.hoisted(() => ({
    props: {
        direction: 'ltr',
        locale: 'en',
        translations: {} as Record<string, string>,
    },
}));
vi.mock('@inertiajs/react', async (original) => ({
    ...(await original<typeof import('@inertiajs/react')>()),
    usePage: () => page,
}));

const area = {
    id: 44,
    country_code: 'AF',
    parent_id: null,
    canonical_name: 'Area',
    display_name: 'Area',
    parent_path: '',
    archived: false,
    protected_code: false,
    children_count: 0,
    level_code: 'district',
    area_code: null,
    is_active: true,
    translations: { en: 'English' },
    removed_translations: { 'ps-AF': 'پخوانی' },
};
const locales: TranslationLocale[] = ['en', 'fa-AF', 'ps-AF'].map((code) => ({
    code,
    english_name: code,
    native_name: null,
    text_direction: code === 'en' ? 'LTR' : 'RTL',
}));
const container = document.createElement('div');
document.body.appendChild(container);
let root: ReturnType<typeof createRoot>;

function mount(
    abilities = { view: true, create: true, update: true },
    languages = locales,
    readOnly = false,
) {
    root = createRoot(container);
    act(() =>
        root.render(
            <AreaFormDialog
                country="AF"
                area={area}
                defaultParent={{ id: null, label: '' }}
                levels={[]}
                translationAbilities={abilities}
                translationLocales={languages}
                open={true}
                translationsOnly={readOnly}
                onOpenChange={() => {}}
            />,
        ),
    );
}
function label(key: string) {
    return translate(page.props.translations, key);
}
function button(key: string) {
    const found = Array.from(document.querySelectorAll('button')).find(
        (b) => b.textContent?.trim() === label(key),
    );
    expect(found, key).toBeDefined();
    return found!;
}
function field(code: string) {
    return document.querySelector<HTMLInputElement>(
        '#area-translation-' + code,
    )!;
}
function edit(code: string, value: string) {
    act(() => {
        const input = field(code);
        Object.getOwnPropertyDescriptor(
            HTMLInputElement.prototype,
            'value',
        )!.set!.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}
afterEach(() => {
    act(() => root.unmount());
    vi.restoreAllMocks();
    Object.assign(page.props, {
        direction: 'ltr',
        locale: 'en',
        translations: {},
    });
});

it.each([
    ['en', 'ltr', {}],
    ['fa-AF', 'rtl', dari],
    ['ps-AF', 'rtl', pashto],
] as const)(
    'sends only changed fields, preserves errors and uses the field language in %s',
    (locale, direction, translations) => {
        Object.assign(page.props, { direction, locale, translations });
        const put = vi.spyOn(router, 'put').mockImplementation(() => {});
        mount();
        expect(
            document.querySelector('[role=dialog]')?.getAttribute('dir'),
        ).toBe(direction);
        expect(field('en').dir).toBe('ltr');
        expect(field('fa-AF').dir).toBe('rtl');
        expect(field('ps-AF').lang).toBe('ps-AF');
        expect(field('ps-AF').readOnly).toBe(true);
        expect(button('Save translations').disabled).toBe(true);
        edit('fa-AF', 'کابل');
        act(() => button('Save translations').click());
        expect(put).toHaveBeenCalledWith(
            '/platform/master-data/administrative-areas/44/translations',
            {
                translations: [
                    {
                        locale_code: 'fa-AF',
                        action: 'create',
                        display_name: 'کابل',
                    },
                ],
            },
            expect.anything(),
        );
        expect(button('Saving translations…').disabled).toBe(true);
        const options = put.mock.calls[0][2];
        const message = label(
            'This translation changed. Reload the area before saving.',
        );
        if (locale !== 'en') expect(message).not.toContain('Reload');
        act(() => {
            options?.onError?.({ 'translations.0.expected_name': message });
            options?.onFinish?.({} as never);
        });
        expect(document.body.textContent).toContain(message);
        expect(field('fa-AF').value).toBe('کابل');
        expect(field('fa-AF').getAttribute('aria-invalid')).toBe('true');
    },
);

it('stages and undoes explicit removal, restores the old value, and refreshes the form baseline', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    mount();
    act(() => button('Remove').click());
    expect(document.body.textContent).toContain('Will be removed on save.');
    act(() => button('Undo').click());
    expect(button('Save translations').disabled).toBe(true);
    act(() => button('Remove').click());
    act(() => button('Restore').click());
    act(() => button('Save translations').click());
    expect(put.mock.calls[0][1]).toEqual({
        translations: [
            { locale_code: 'en', action: 'remove', expected_name: 'English' },
            {
                locale_code: 'ps-AF',
                action: 'restore',
                expected_name: 'پخوانی',
            },
        ],
    });
    const options = put.mock.calls[0][2];
    act(() => {
        options?.onSuccess?.({
            props: {
                areas: {
                    data: [
                        {
                            ...area,
                            translations: { 'ps-AF': 'پخوانی' },
                            removed_translations: { en: 'English' },
                        },
                    ],
                },
            },
        } as never);
        options?.onFinish?.({} as never);
    });
    expect(field('en').readOnly).toBe(true);
    expect(field('ps-AF').readOnly).toBe(false);
    expect(button('Save translations').disabled).toBe(true);
});

it('never treats clearing text as a removal', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    mount({ view: true, create: false, update: true });
    expect(field('fa-AF').readOnly).toBe(true);
    edit('en', '');
    act(() => button('Save translations').click());
    expect(put.mock.calls[0][1]).toEqual({
        translations: [
            {
                locale_code: 'en',
                action: 'update',
                expected_name: 'English',
                display_name: '',
            },
        ],
    });
});

it('shows existing translations read only to a viewer without parent update', () => {
    mount({ view: true, create: false, update: false }, locales, true);
    expect(field('en').readOnly).toBe(true);
    expect(document.querySelector('#area-code')).toBeNull();
    expect(document.body.textContent).not.toContain('Save translations');
});
it('shows access denied without exposing names', () => {
    mount({ view: false, create: false, update: false });
    expect(document.querySelector('[role=alert]')?.textContent).toContain(
        'permission',
    );
    expect(field('en')).toBeNull();
});
it('shows empty language state', () => {
    mount({ view: true, create: true, update: true }, []);
    expect(document.body.textContent).toContain(
        'No enabled languages are available.',
    );
    expect(document.body.textContent).not.toContain('Save translations');
});

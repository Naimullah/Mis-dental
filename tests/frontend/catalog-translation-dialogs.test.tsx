import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import { CatalogTranslationsDialog } from '@/components/catalog-translations-dialog';
import { TypeTranslationsDialog } from '@/components/type-translations-dialog';

vi.mock('@inertiajs/react', () => ({
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

vi.mock('@/components/ui/dialog', () => {
    const renderChildren = ({ children }: { children: ReactNode }) => children;

    return {
        Dialog: renderChildren,
        DialogContent: renderChildren,
        DialogDescription: renderChildren,
        DialogFooter: renderChildren,
        DialogHeader: renderChildren,
        DialogTitle: renderChildren,
    };
});

const locales = [
    {
        code: 'en',
        english_name: 'English',
        native_name: 'English',
        text_direction: 'LTR',
    },
    {
        code: 'fa-AF',
        english_name: 'Dari',
        native_name: 'دری',
        text_direction: 'RTL',
    },
    {
        code: 'ps-AF',
        english_name: 'Pashto',
        native_name: 'پښتو',
        text_direction: 'RTL',
    },
];
const names = { en: 'Example', 'fa-AF': 'نمونه', 'ps-AF': 'بېلګه' };
const close = () => undefined;

describe('P02 translation dialog fields', () => {
    it.each([
        ['countries', 'AF', 160],
        ['currencies', 'AFN', 120],
    ] as const)(
        'renders localized %s names with their writing direction',
        (catalog, code, limit) => {
            const html = renderToStaticMarkup(
                <CatalogTranslationsDialog
                    data={{
                        locales,
                        names: { [code]: names },
                        displayNames: {},
                    }}
                    code={code}
                    name="Example"
                    url={`/platform/master-data/${catalog}/${code}/translations`}
                    maxLength={limit}
                    onClose={close}
                />,
            );

            expect(html).toMatch(/<input[^>]*dir="ltr"[^>]*value="Example"/);
            expect(html).toMatch(/<input[^>]*dir="rtl"[^>]*value="نمونه"/);
            expect(html).toMatch(/<input[^>]*dir="rtl"[^>]*value="بېلګه"/);
            expect(html).toContain(`maxLength="${limit}"`);
        },
    );

    it.each([
        ['license-types', 180, 'Help text'],
        ['identity-document-types', 160, 'Help text'],
        ['tax-codes', 140, 'Explanation'],
    ] as const)(
        'renders localized %s names and optional text',
        (catalog, limit, label) => {
            const translations = Object.fromEntries(
                Object.entries(names).map(([code, display_name]) => [
                    code,
                    { display_name, help_text: display_name },
                ]),
            );
            const html = renderToStaticMarkup(
                <TypeTranslationsDialog
                    data={{
                        locales,
                        translations: { 1: translations },
                        localized: {},
                    }}
                    type={{ id: 1, code: 'EXAMPLE', name: 'Example' }}
                    url={`/platform/master-data/${catalog}/1/translations`}
                    maxLength={limit}
                    helpLabel={label}
                    helpMaxLength={catalog === 'tax-codes' ? 4000 : undefined}
                    onClose={close}
                />,
            );

            expect(html).toMatch(/<input[^>]*dir="ltr"[^>]*value="Example"/);
            expect(html).toMatch(/<input[^>]*dir="rtl"[^>]*value="نمونه"/);
            expect(html).toMatch(/<input[^>]*dir="rtl"[^>]*value="بېلګه"/);
            expect(html).toContain(label);
            expect(html).toContain(`maxLength="${limit}"`);
        },
    );
});

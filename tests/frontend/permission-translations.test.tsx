import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import { TranslationEditor } from '@/components/translation-editor';

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

it('shows existing permission translations without write controls for a viewer', () => {
    const markup = renderToStaticMarkup(
        <TranslationEditor
            locales={[
                {
                    code: 'fa-AF',
                    english_name: 'Dari',
                    native_name: 'دری',
                    text_direction: 'RTL',
                    is_active: true,
                },
            ]}
            translations={[
                {
                    locale_code: 'fa-AF',
                    display_name: 'نمونه',
                    description: null,
                },
            ]}
            displayNameMaxLength={120}
            onSuccess={() => undefined}
        />,
    );

    expect(markup).toContain('نمونه');
    expect(markup).toContain('fa-AF');
    expect(markup).toContain('disabled');
    expect(markup).not.toContain('Choose a language');
    expect(markup).not.toContain('type="submit"');
});

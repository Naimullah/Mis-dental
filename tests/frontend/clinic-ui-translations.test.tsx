// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ClinicUiTranslations from '@/pages/platform/tenants/clinics/ui-translations/index';

const state = vi.hoisted(() => ({
    direction: 'ltr',
    translations: {} as Record<string, string>,
    processing: false,
    errors: {} as Record<string, string>,
    router: { get: vi.fn(), patch: vi.fn(), delete: vi.fn() },
    form: { post: vi.fn(), put: vi.fn(), transform: vi.fn(), setData: vi.fn(), clearErrors: vi.fn() },
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: state.router,
    usePage: () => ({ props: state }),
    useForm: (data: object) => ({ data, errors: state.errors, processing: state.processing, ...state.form }),
}));

afterEach(() => {
    state.direction = 'ltr';
    state.translations = {};
    state.processing = false;
    state.errors = {};
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.clearAllMocks();
});

const props = {
    clinic: { id: 50, name: 'Smile Clinic' },
    clinicUiTranslationsUrl: '/clinic/50/ui-translations',
    filters: {
        archived: 0,
        q: null,
        locale: null,
        status: null,
        sort: 'updated_at',
        direction: 'desc',
    },
    overrides: {
        data: [
            {
                id: 1,
                locale_code: 'fa-AF',
                translation_key: 'clinic.welcome',
                message_text: 'Greetings, :clinic',
                review_status: 'pending' as const,
                version: 'version',
            },
        ],
        prev_page_url: null,
        next_page_url: null,
    },
    catalog: { 'clinic.welcome': 'Welcome to :clinic' },
    eligibleLocales: ['fa-AF'],
    canCreate: false,
    canDelete: false,
    canRestore: false,
    canEdit: false,
    canReview: false,
};

describe('clinic interface translation overrides', () => {
    it('shows a plain-text preview and the source with RTL layout', () => {
        state.direction = 'rtl';
        const html = renderToStaticMarkup(<ClinicUiTranslations {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Greetings, Smile Clinic');
        expect(html).toContain('Welcome to :clinic');
        expect(html).not.toContain('>Approve</button>');
        expect(html).not.toContain('Submit for review');
    });

    it('keeps edit and review controls independent', () => {
        const editor = renderToStaticMarkup(
            <ClinicUiTranslations {...props} canCreate canEdit />,
        );
        expect(editor).toContain('Submit for review');
        expect(editor).not.toContain('>Approve</button>');
        const reviewer = renderToStaticMarkup(
            <ClinicUiTranslations {...props} canReview />,
        );
        expect(reviewer).toContain('>Approve</button>');
        expect(reviewer).toContain('>Reject</button>');
        expect(reviewer).not.toContain('Submit for review');
    });

    it.each(['en', 'fa-AF', 'ps-AF'])('renders the %s labels and direction', (locale) => {
        state.direction = locale === 'en' ? 'ltr' : 'rtl';
        if (locale !== 'en') {
            state.translations = JSON.parse(readFileSync('lang/' + locale + '.json', 'utf8'));
        }
        const html = renderToStaticMarkup(<ClinicUiTranslations {...props} canCreate canDelete canReview />);
        expect(html).toContain('dir="' + state.direction + '"');
        for (const key of ['Interface translations', 'Translation list', 'Submit for review', 'Archive', 'Approve']) {
            const label = locale === 'en' ? key : state.translations[key];
            expect(label).toBeTruthy();
            expect(html).toContain(label);
        }
        expect(html).toContain('dir="auto"');
        expect(html).toContain('<bdi>clinic.welcome</bdi>');
    });

    it('shows loading, validation and empty states and hides creation for update-only access', () => {
        state.processing = true;
        state.errors = { message_text: 'Invalid message' };
        const html = renderToStaticMarkup(<ClinicUiTranslations {...props} canCreate
            overrides={{ ...props.overrides, data: [] }} />);
        expect(html).toContain('Loading…');
        expect(html).toContain('Invalid message');
        expect(html).toContain('No translation overrides found.');
        state.processing = false;
        const updateOnly = renderToStaticMarkup(<ClinicUiTranslations {...props} canEdit />);
        expect(updateOnly).toContain('>Edit</a>');
        expect(updateOnly).not.toContain('Submit for review');
    });

    it('submits the correct row and version for edits, archive and restore', async () => {
        (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
        const el = document.createElement('div');
        const root = createRoot(el);
        const url = props.clinicUiTranslationsUrl + '/1';
        const click = async (label: string) => {
            const button = Array.from(el.querySelectorAll<HTMLElement>('button,a')).find(item => item.textContent === label);
            expect(button).toBeDefined();
            await act(async () => button!.click());
        };
        try {
            await act(async () => root.render(<ClinicUiTranslations {...props} canCreate canEdit canDelete />));
            const submit = async () => {
                await act(async () => {
                    el.querySelector('form#translation-editor')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
                });
            };
            await submit();
            expect(state.form.post).toHaveBeenCalledWith(props.clinicUiTranslationsUrl, expect.anything());
            await click('Edit');
            await submit();
            expect(state.form.put).toHaveBeenCalledWith(url, expect.anything());
            expect(state.form.transform.mock.calls.at(-1)![0]({})).toEqual({ version: 'version' });
            vi.stubGlobal('confirm', vi.fn(() => true));
            await click('Archive');
            expect(state.router.delete).toHaveBeenCalledWith(url, expect.objectContaining({ data: { version: 'version' } }));
            await act(async () => state.router.delete.mock.calls[0][1].onFinish());
            await act(async () => root.render(<ClinicUiTranslations {...props} canDelete canReview canEdit canRestore
                filters={{ ...props.filters, archived: '1' }} />));
            expect(el.textContent).not.toContain('Submit for review');
            expect(Array.from(el.querySelectorAll('button'), item => item.textContent)).not.toContain('Approve');
            await click('Restore');
            expect(state.router.patch).toHaveBeenCalledWith(url + '/restore', { version: 'version' }, expect.anything());
        } finally {
            await act(async () => root.unmount());
        }
    });
});

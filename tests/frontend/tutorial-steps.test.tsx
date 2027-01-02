import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import TutorialStepsIndex from '@/pages/platform/tenants/tutorial-steps/index';
import type { TutorialStepRow } from '@/types/tutorial';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), post: vi.fn(), put: vi.fn() },
    setLayoutProps: vi.fn(),
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        transform: vi.fn(),
        clearErrors: vi.fn(),
        reset: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
    }),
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

const welcome: TutorialStepRow = {
    step_code: 'welcome',
    sort_order: 1,
    applies_to_role: null,
    is_active: true,
    title: 'Welcome',
    languages: [
        { locale_code: 'en', title: 'Welcome', description: 'Start here.' },
        {
            locale_code: 'fa-AF',
            title: 'خوش آمدید',
            description: 'از اینجا شروع کنید.',
        },
    ],
};
const adminTour: TutorialStepRow = {
    step_code: 'admin.tour',
    sort_order: 2,
    applies_to_role: 'platform_admin',
    is_active: false,
    title: 'Admin tour',
    languages: [
        { locale_code: 'en', title: 'Admin tour', description: 'For admins.' },
    ],
};

function render(rows: TutorialStepRow[] = [welcome, adminTour], manage = true, viewTranslations = true) {
    return renderToStaticMarkup(
        <TutorialStepsIndex
            abilities={{
                view: true, create: manage, update: manage, archive: manage, restore: manage,
                viewTranslations, createTranslation: manage, updateTranslation: manage,
            }}
            steps={{
                data: rows,
                current_page: 1,
                last_page: 1,
                from: rows.length ? 1 : null,
                to: rows.length || null,
                total: rows.length,
                per_page: 25,
                prev_page_url: null,
                next_page_url: null,
            }}
            filters={{
                q: '',
                locale: '',
                audience: 'all',
                status: 'all',
                sort: 'sort_order',
                dir: 'asc',
                per_page: 25,
            }}
            languageOptions={[
                { code: 'en', name: 'English', direction: 'ltr' },
                { code: 'fa-AF', name: 'دری', direction: 'rtl' },
            ]}
            roleOptions={[
                { code: 'platform_admin', name: 'Platform Administrator' },
            ]}
        />,
    );
}

describe('Tutorial steps screen', () => {
    it('lists each step once with its languages, audience and status', () => {
        const screen = render();

        expect(screen).toContain('Add tutorial step');
        expect(screen.match(/>welcome</g)?.length).toBe(1);
        expect(screen).toContain('admin.tour');
        expect(screen).toContain('Everyone');
        expect(screen).toContain('Platform Administrator');
        expect(screen).toContain('fa-AF');
        expect(screen).toContain('Inactive');
        expect(screen.match(/Settings<\/button>/g)?.length).toBe(2);
        expect(screen).toContain('Showing 1–2 of 2');
    });

    it('separates reading translations from managing the step', () => {
        expect(render([welcome], false)).toContain('>Languages</button>');
        expect(render([welcome], false, false)).not.toContain('>Languages</button>');
    });

    it('offers no delete action', () => {
        expect(render()).not.toMatch(/Delete/);
    });

    it('shows an empty state', () => {
        expect(render([])).toContain('No tutorial steps found.');
    });
});

it('limits editing and lifecycle actions to eligible rows and permissions', () => {
    const readOnly = render([adminTour], false);
    for (const action of ['Add tutorial step', 'Settings', 'Archive', 'Restore']) {
        expect(readOnly).not.toContain('>' + action + '<');
    }
    expect(render([adminTour])).toContain('>Archive<');
    expect(render([{ ...adminTour, protected: true }])).not.toContain('>Archive<');
    const archived = render([{ ...adminTour, archived: true }]);
    expect(archived).toContain('>Restore<');
    expect(archived).not.toContain('>Settings<');
});

// @vitest-environment happy-dom
import { router } from '@inertiajs/react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import Areas from '@/pages/platform/master-data/administrative-areas/index';
import Forbidden from '@/pages/errors/forbidden';

const page = vi.hoisted(() => ({
    props: {
        locale: 'en',
        direction: 'ltr',
        translations: {} as Record<string, string>,
        errors: {},
    },
}));
vi.mock('@inertiajs/react', async (original) => ({
    ...(await original<typeof import('@inertiajs/react')>()),
    Head: () => null,
    setLayoutProps: vi.fn(),
    usePage: () => page,
}));

const row = {
    id: 8,
    country_code: 'AF',
    parent_id: null,
    level_code: 'district',
    area_code: 'D8',
    canonical_name: 'Sample',
    display_name: 'Sample',
    children_count: 0,
    parent_path: '',
    is_active: false,
    archived: false,
    protected_code: false,
    translations: {},
};
const props = {
    areas: {
        data: [row],
        current_page: 1,
        total: 1,
        from: 1,
        to: 1,
        last_page: 1,
        per_page: 25,
        prev_page_url: null,
        next_page_url: null,
    },
    countries: [{ iso2: 'AF', english_name: 'Afghanistan', is_active: true }],
    ancestors: [],
    levels: ['district'],
    translationLocales: [],
    filters: {
        country: 'AF',
        parent: null,
        q: '',
        level: 'all',
        status: 'all',
        sort: 'canonical_name',
        dir: 'asc',
        per_page: 25,
    } as const,
    exportsAvailable: { pdf: true, xlsx: true },
    abilities: {
        view: true,
        create: true,
        update: true,
        archive: true,
        restore: true,
        export: true,
    },
};
const container = document.createElement('div');
document.body.appendChild(container);
let root: ReturnType<typeof createRoot>;

function mount(data = props) {
    root = createRoot(container);
    act(() => root.render(<Areas {...data} />));
}
function label(key: string) {
    return translate(page.props.translations, key);
}
function click(key: string) {
    const button = Array.from(document.querySelectorAll('button')).find(
        (b) => b.textContent?.trim() === label(key),
    );
    expect(button, key).toBeDefined();
    act(() => button!.click());
}
afterEach(() => {
    act(() => root.unmount());
    vi.restoreAllMocks();
    Object.assign(page.props, {
        locale: 'en',
        direction: 'ltr',
        translations: {},
    });
});

it.each([
    ['en', 'ltr', {}],
    ['fa-AF', 'rtl', dari],
    ['ps-AF', 'rtl', pashto],
] as const)(
    'renders the list, both forms, errors and denial in %s',
    async (locale, direction, translations) => {
        Object.assign(page.props, { locale, direction, translations });
        const put = vi.spyOn(router, 'put').mockImplementation(() => {});
        mount();
        expect(
            container.querySelector('.module-index')?.getAttribute('dir'),
        ).toBe(direction);
        expect(container.textContent).toContain(label('Administrative areas'));
        if (locale !== 'en') {
            for (const key of [
                'Administrative areas',
                'Edit area',
                'Add area',
                'Canonical name',
                'Parent area',
                'Area code',
                'Archive',
                'Restore',
                'Access denied',
                'Loading areas…',
            ]) {
                expect(label(key)).not.toBe(key);
            }
        }
        click('Add area');
        expect(
            document.querySelector('[role=dialog]')?.getAttribute('dir'),
        ).toBe(direction);
        expect(document.querySelector('#area-active')).not.toBeNull();
        click('Cancel');
        click('Edit');
        expect(document.querySelector('#area-active')).toBeNull();
        expect(document.querySelector('#area-code')?.getAttribute('dir')).toBe(
            'ltr',
        );
        expect(
            document.querySelector('#area-canonical-name')?.getAttribute('dir'),
        ).toBe('auto');
        expect(document.querySelector('[role=dialog]')?.textContent).toContain(
            label('Canonical name'),
        );
        click('Save');
        expect(put).toHaveBeenCalledWith(
            '/platform/master-data/administrative-areas/8',
            {
                area_code: 'D8',
                canonical_name: 'Sample',
                level_code: 'district',
                parent_id: null,
            },
            expect.anything(),
        );
        const options = put.mock.calls[0][2];
        await act(async () => {
            options?.onError?.({
                area_code: label('This area code is already in use.'),
            });
        });
        expect(document.querySelector('[role=dialog]')?.textContent).toContain(
            label('This area code is already in use.'),
        );
        act(() => root.render(<Forbidden />));
        expect(container.querySelector('[role=alert]')?.textContent).toBe(
            label('You do not have access to this page.'),
        );
        expect(container.querySelector('section')?.dir).toBe(direction);
    },
);

it('hides actions and exports from viewers, shows empty and loading states', () => {
    const get = vi.spyOn(router, 'get').mockImplementation(() => {});
    mount({
        ...props,
        abilities: {
            view: true,
            create: false,
            update: false,
            archive: false,
            restore: false,
            export: false,
        },
    });
    for (const key of [
        'Add area',
        'Edit',
        'Archive',
        'Export Excel',
        'Export PDF',
    ])
        expect(container.textContent).not.toContain(key);
    click('Ascending');
    expect(get.mock.calls[0][1]).toMatchObject({ dir: 'desc' });
    const options = get.mock.calls[0][2];
    act(() => {
        options?.onStart?.({} as never);
    });
    expect(container.querySelector('[role=status]')?.textContent).toBe(
        'Loading areas…',
    );
    act(() => {
        options?.onFinish?.({} as never);
    });
    act(() =>
        root.render(
            <Areas {...props} areas={{ ...props.areas, data: [], total: 0 }} />,
        ),
    );
    expect(container.textContent).toContain('No areas found.');
});

it.each(['Archive', 'Restore'])('requires confirmation before %s', (action) => {
    const patch = vi.spyOn(router, 'patch').mockImplementation(() => {});
    mount({
        ...props,
        areas: {
            ...props.areas,
            data: [{ ...row, archived: action === 'Restore' }],
        },
    });
    click(action);
    expect(patch).not.toHaveBeenCalled();
    click('Confirm');
    expect(patch).toHaveBeenCalledWith(
        '/platform/master-data/administrative-areas/8/' + action.toLowerCase(),
        {},
        expect.anything(),
    );
});

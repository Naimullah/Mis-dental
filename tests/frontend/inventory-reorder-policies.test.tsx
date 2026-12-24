// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import ReorderPolicies from '@/pages/clinic/inventory-reorder-policies/index';

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const api = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    transform: vi.fn(),
    errors: {} as Record<string, string>,
    props: { translations: {} as Record<string, string>, direction: 'ltr' },
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: api.router,
    usePage: () => ({ props: api.props }),
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: api.errors,
        processing: false,
        setData: vi.fn(),
        transform: api.transform,
        post: api.post,
        put: api.put,
    }),
}));

const url = '/clinics/50/branches/3/inventory-reorder-policies';
const row = {
    id: 7,
    item_name: 'Dental gel',
    sku: 'GEL',
    base_unit_code: 'ml',
    location_name: 'Main store',
    location_code: 'MAIN',
    minimum_quantity: '0.5000',
    reorder_quantity: '12.3456',
    is_active: true,
    archived: false,
};
let root: ReturnType<typeof createRoot>;
function mount(
    data: Parameters<typeof ReorderPolicies>[0]['policies']['data'] = [row],
    edit = true,
) {
    const div = document.createElement('div');
    document.body.append(div);
    root = createRoot(div);
    act(() =>
        root.render(
            <ReorderPolicies
                clinic={{ id: 50, name: 'Clinic' }}
                filters={{
                    q: '',
                    status: 'all',
                    sort: 'item',
                    dir: 'asc',
                }}
                branch={{ id: 3, name: 'Main' }}
                items={[
                    {
                        id: 2,
                        name: 'Dental gel',
                        sku: 'GEL',
                        base_unit_code: 'ml',
                        precision: 4,
                    },
                ]}
                locations={[{ id: 4, name: 'Main store', code: 'MAIN' }]}
                abilities={{ create: edit, update: edit }}
                policies={{
                    data,
                    current_page: 1,
                    last_page: 2,
                    from: 1,
                    to: 1,
                    total: 26,
                    per_page: 25,
                    prev_page_url: null,
                    next_page_url: url + '?page=2',
                }}
            />,
        ),
    );
    return div;
}
const click = (label: string) =>
    act(() => {
        [...document.querySelectorAll('button')]
            .find((b) => b.textContent === label)!
            .click();
    });
const submit = () =>
    act(() => {
        document
            .querySelector('[role=dialog] form')!
            .dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );
    });

afterEach(() => {
    act(() => root.unmount());
    document.body.innerHTML = '';
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    api.props = { translations: {}, direction: 'ltr' };
    api.errors = {};
});

it.each(['fa-AF', 'ps-AF'])(
    'renders %s list and dialogs RTL with LTR quantities',
    (locale) => {
        const messages = JSON.parse(
            readFileSync(`lang/${locale}.json`, 'utf8'),
        );
        api.props = { translations: messages, direction: 'rtl' };
        const div = mount();
        expect(div.querySelector('.module-index')?.getAttribute('dir')).toBe(
            'rtl',
        );
        expect(div.textContent).toContain(messages['Reorder policies']);
        expect(
            [...div.querySelectorAll('bdi[dir=ltr]')].map(
                (el) => el.textContent,
            ),
        ).toContain('12.3456 ml');
        click(messages.Edit);
        expect(
            document.querySelector('[role=dialog]')?.getAttribute('dir'),
        ).toBe('rtl');
        expect(
            document
                .querySelector('input[name=minimum_quantity]')
                ?.getAttribute('dir'),
        ).toBe('ltr');
        const src = readFileSync(
            'resources/js/pages/clinic/inventory-reorder-policies/index.tsx',
            'utf8',
        );
        const keys = [...src.matchAll(/\bt\(\s*["']([^"']+)["']/g)].map(
            (m) => m[1],
        );
        for (const key of [
            ...keys,
            'Item',
            'Stock location',
            'Minimum quantity',
            'Reorder quantity',
            'Status',
            'All',
            'Activate',
            'Deactivate',
            'Archive',
            'Restore',
        ])
            expect(messages[key], key).toBeTruthy();
    },
);

it('creates and edits only the quantities and shows field errors', () => {
    api.errors = { reorder_quantity: 'Amount required' };
    mount();
    click('Add reorder policy');
    expect(document.querySelectorAll('[role=dialog] select')).toHaveLength(2);
    expect(document.body.textContent).toContain('Amount required');
    submit();
    expect(api.post).toHaveBeenCalledWith(url, expect.anything());
    click('Cancel');
    click('Edit');
    expect(document.querySelectorAll('[role=dialog] select')).toHaveLength(0);
    expect(
        document.querySelector<HTMLInputElement>('[name=minimum_quantity]')
            ?.value,
    ).toBe('0.5');
    submit();
    expect(
        api.transform.mock.calls[0][0]({
            item_id: 3,
            stock_location_id: 9,
            minimum_quantity: '1',
            reorder_quantity: '5',
        }),
    ).toEqual({ minimum_quantity: '1', reorder_quantity: '5' });
    expect(api.put).toHaveBeenCalledWith(url + '/7', expect.anything());
});

it('limits actions to valid states and surfaces errors and loading', () => {
    const div = mount([
        row,
        { ...row, id: 8, is_active: false },
        { ...row, id: 9, is_active: false, archived: true },
    ]);
    expect(
        [...div.querySelectorAll('tbody tr')].map((tr) =>
            [...tr.querySelectorAll('button')].map((b) => b.textContent),
        ),
    ).toEqual([
        ['Edit', 'Deactivate'],
        ['Edit', 'Activate', 'Archive'],
        ['Restore'],
    ]);
    vi.stubGlobal('confirm', () => true);
    click('Deactivate');
    expect(api.router.patch).toHaveBeenCalledWith(
        url + '/7/deactivate',
        {},
        expect.anything(),
    );
    click('Archive');
    expect(api.router.delete).toHaveBeenCalledWith(
        url + '/8',
        expect.anything(),
    );
    click('Restore');
    expect(api.router.post).toHaveBeenCalledWith(
        url + '/9/restore',
        {},
        expect.anything(),
    );
    click('Next');
    const [, params, options] = api.router.get.mock.calls[0];
    expect(params.page).toBe(2);
    act(() => {
        options.onStart();
    });
    expect(div.textContent).toContain('Loading…');
    act(() => {
        options.onError({ status: 'Protected' });
        options.onFinish();
    });
    expect(div.querySelector('[role=alert]')?.textContent).toBe('Protected');
});

it('searches and filters the policy list', () => {
    const div = mount();
    const input = div.querySelector<HTMLInputElement>('[name=q]')!;
    input.value = 'gel';
    click('Search');
    expect(api.router.get).toHaveBeenCalledWith(
        url,
        expect.objectContaining({ q: 'gel' }),
        expect.anything(),
    );
    const select = div.querySelector<HTMLSelectElement>('[aria-label=Status]')!;
    act(() => {
        select.value = 'archived';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    expect(api.router.get).toHaveBeenCalledWith(
        url,
        expect.objectContaining({ status: 'archived' }),
        expect.anything(),
    );
});

it('hides changes for view-only users', () => {
    const div = mount([row], false);
    expect(div.querySelectorAll('tbody button')).toHaveLength(0);
    expect(div.textContent).not.toContain('Add reorder policy');
});
it('shows the empty list', () => {
    expect(mount([]).textContent).toContain('No reorder policies yet.');
});

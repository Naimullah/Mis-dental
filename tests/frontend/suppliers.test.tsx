// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import Suppliers from '@/pages/clinic/suppliers/index';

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

const url = '/clinic/50/suppliers';
const row = {
    id: 7,
    supplier_code: 'SUP-7',
    legal_name: 'Dental',
    contact_name: 'Contact',
    country_code: 'AF',
    phone_e164: '+93700000000',
    email: 'name@example.test',
    status: 'active' as const,
    archived: false,
};
let root: ReturnType<typeof createRoot>;
function mount(
    data: Parameters<typeof Suppliers>[0]['suppliers']['data'] = [row],
    edit = true,
) {
    const div = document.createElement('div');
    document.body.append(div);
    root = createRoot(div);
    act(() =>
        root.render(
            <Suppliers
                clinic={{ id: 50, name: 'Clinic' }}
                filters={{
                    q: '',
                    status: 'all',
                    sort: 'legal_name',
                    dir: 'asc',
                }}
                countries={[{ iso2: 'AF', english_name: 'Afghanistan' }]}
                abilities={{ create: edit, update: edit }}
                suppliers={{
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
    'renders the %s list and editing dialog RTL and keeps contact values LTR',
    (locale) => {
        const messages = JSON.parse(
            readFileSync(`lang/${locale}.json`, 'utf8'),
        );
        api.props = { translations: messages, direction: 'rtl' };
        const div = mount();
        expect(div.querySelector('.module-index')?.getAttribute('dir')).toBe(
            'rtl',
        );
        expect(div.textContent).toContain(messages.Suppliers);
        expect(
            [...div.querySelectorAll('bdi[dir=ltr]')].map((b) => b.textContent),
        ).toEqual([row.supplier_code, row.phone_e164, row.email]);
        click(messages.Edit);
        expect(
            document.querySelector('[role=dialog]')?.getAttribute('dir'),
        ).toBe('rtl');
        expect(
            document
                .querySelector('input[name=phone_e164]')
                ?.getAttribute('dir'),
        ).toBe('ltr');
        expect(document.body.textContent).toContain(messages['Edit supplier']);
        const src = readFileSync(
            'resources/js/pages/clinic/suppliers/index.tsx',
            'utf8',
        );
        const keys = [...src.matchAll(/\bt\(\s*["']([^"']+)["']/g)].map(
            (m) => m[1],
        );
        for (const key of [
            ...keys,
            'Blocked',
            'Block',
            'Unblock',
            'Activate',
            'Deactivate',
            'Archive',
            'Restore',
            'Active',
            'Inactive',
            'Supplier code',
            'Legal name',
            'Contact name',
            'Phone',
            'Email',
            'Status',
            'All',
            'Actions',
        ])
            expect(messages[key], key).toBeTruthy();
    },
);

it('creates and shows validation errors, then edits without the immutable code', () => {
    api.errors = { email: 'Invalid email' };
    mount();
    click('Add supplier');
    expect(document.body.textContent).toContain('Invalid email');
    submit();
    expect(api.post).toHaveBeenCalledWith(url, expect.anything());
    click('Cancel');
    click('Edit');
    expect(
        document.querySelector<HTMLInputElement>('input[name=supplier_code]')
            ?.readOnly,
    ).toBe(true);
    submit();
    expect(api.put).toHaveBeenCalledWith(url + '/7', expect.anything());
    expect(
        api.transform.mock.calls[0][0]({
            supplier_code: 'X',
            legal_name: 'Test',
        }),
    ).toEqual({ legal_name: 'Test' });
});

it('offers only valid actions and handles pagination, loading and refusal messages', () => {
    const div = mount([
        row,
        { ...row, id: 8, status: 'blocked' },
        { ...row, id: 9, status: 'inactive' },
        { ...row, id: 10, archived: true, status: 'inactive' },
    ]);
    expect(
        [...div.querySelectorAll('tbody tr')].map((tr) =>
            [...tr.querySelectorAll('button')].map((b) => b.textContent),
        ),
    ).toEqual([
        ['Edit', 'Block', 'Deactivate'],
        ['Edit', 'Unblock'],
        ['Edit', 'Activate', 'Archive'],
        ['Restore'],
    ]);
    vi.stubGlobal('confirm', () => true);
    click('Block');
    expect(api.router.patch).toHaveBeenCalledWith(
        url + '/7/block',
        {},
        expect.anything(),
    );
    click('Archive');
    expect(api.router.delete).toHaveBeenCalledWith(
        url + '/9',
        expect.anything(),
    );
    click('Restore');
    expect(api.router.post).toHaveBeenCalledWith(
        url + '/10/restore',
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
        options.onError({ status: 'Refused' });
        options.onFinish();
    });
    expect(div.querySelector('[role=alert]')?.textContent).toBe('Refused');
});

it('hides private fields and actions from view-only users', () => {
    const div = mount([row], false);
    expect(div.textContent).not.toContain(row.email);
    expect(div.textContent).not.toContain(row.phone_e164);
    expect(div.querySelectorAll('tbody button')).toHaveLength(0);
    expect(div.textContent).not.toContain('Add supplier');
});

it('displays the empty list', () => {
    expect(mount([]).textContent).toContain('No suppliers yet.');
});

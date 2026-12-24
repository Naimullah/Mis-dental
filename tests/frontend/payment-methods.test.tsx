// @vitest-environment happy-dom
import { router } from '@inertiajs/react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import PaymentMethods from '@/pages/payment-methods/index';

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: () => null,
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (key: string) => key, direction: 'rtl' }),
}));

const base = '/platform/payment-methods';
const methods = {
    current_page: 1,
    last_page: 2,
    from: 1,
    to: 3,
    total: 21,
    per_page: 20,
    prev_page_url: null,
    next_page_url: base + '?page=2',
    data: [
        {
            code: 'CASH',
            english_name: 'Cash',
            is_active: false,
            deleted_at: null,
        },
        {
            code: 'OTHER',
            english_name: 'Other',
            is_active: false,
            deleted_at: null,
        },
        {
            code: 'OLD',
            english_name: 'Old',
            is_active: false,
            deleted_at: '2026-01-01',
        },
    ],
};
const props = {
    base,
    methods,
    filters: {},
    catalogOnly: false,
    protectedMethods: { CASH: 'Cash' },
    abilities: { store: true, update: true, archive: true, restore: true },
};
const container = document.createElement('div');
document.body.appendChild(container);
let root: ReturnType<typeof createRoot>;
function render(data = props) {
    root = createRoot(container);
    act(() => root.render(<PaymentMethods {...data} />));
}
function click(label: string) {
    const button = Array.from(document.querySelectorAll('button')).find(
        (b) => b.textContent === label,
    );
    expect(button).toBeDefined();
    act(() => button!.click());
}
afterEach(() => {
    act(() => root.unmount());
    vi.restoreAllMocks();
});

it('shows the empty catalog without management controls', () => {
    render({
        ...props,
        catalogOnly: true,
        abilities: {
            store: false,
            update: false,
            archive: false,
            restore: false,
        },
        methods: { ...methods, data: [] },
    });
    expect(container.textContent).toContain('No payment methods found.');
    expect(container.textContent).not.toContain('Add payment method');
    expect(container.querySelector('section')?.dir).toBe('rtl');
    expect(container.querySelector('select[aria-label=Status]')).toBeNull();
});

it('keeps the code immutable when editing and sends only editable fields', () => {
    const put = vi.spyOn(router, 'put').mockImplementation(() => {});
    render();
    click('Edit');
    expect(document.querySelectorAll('[role=dialog] input')).toHaveLength(2);
    act(() =>
        document
            .querySelector<HTMLInputElement>(
                '[role=dialog] input[type=checkbox]',
            )!
            .click(),
    );
    click('Save');
    expect(put).toHaveBeenCalledWith(
        base + '/CASH',
        { english_name: 'Cash', is_active: true },
        expect.anything(),
    );
});

it.each([
    ['Archive', 'OTHER'],
    ['Restore', 'OLD'],
])('confirms %s and submits no writable fields', (action, code) => {
    const patch = vi.spyOn(router, 'patch').mockImplementation(() => {});
    render();
    expect(container.querySelector('li')?.textContent).not.toContain('Archive');
    click(action);
    expect(patch).not.toHaveBeenCalled();
    act(() =>
        document
            .querySelector<HTMLButtonElement>(
                '[role=dialog] button[type=submit]',
            )!
            .click(),
    );
    expect(patch).toHaveBeenCalledWith(
        base + '/' + code + '/' + action.toLowerCase(),
        {},
        expect.anything(),
    );
});

it('shows loading and prevents duplicate paging while navigating', () => {
    const get = vi.spyOn(router, 'get').mockImplementation(() => {});
    render();
    click('Next');
    const [url, , options] = get.mock.calls[0];
    expect(url).toBe(methods.next_page_url);
    act(() => {
        options?.onStart?.({} as never);
    });
    expect(container.textContent).toContain('Loading…');
    click('Next');
    expect(get).toHaveBeenCalledTimes(1);
    act(() => {
        options?.onFinish?.({} as never);
    });
    expect(container.textContent).not.toContain('Loading…');
});

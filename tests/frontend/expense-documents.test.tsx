// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import ExpenseDocuments from '@/pages/clinic/expenses/documents';

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), delete: vi.fn(), put: vi.fn(), post: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    errors: {} as Record<string, string>,
}));
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');
    return {
        Head: () => null,
        Link: ({ children }: { children: React.ReactNode }) => (
            <span>{children}</span>
        ),
        router: inertia.router,
        useForm: (initial: Record<string, unknown>) => {
            const [data, set] = useState(initial);
            return {
                data,
                errors: inertia.errors,
                processing: false,
                setData: (
                    key: string | Record<string, unknown>,
                    value?: unknown,
                ) =>
                    set((now) =>
                        typeof key === 'string'
                            ? { ...now, [key]: value }
                            : key,
                    ),
                reset: () => set(initial),
                post: inertia.post,
                put: inertia.put,
            };
        },
    };
});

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

const roots: (() => void)[] = [];
const row = {
    id: 4,
    document_type: 'invoice' as const,
    uploader: 'Sample member',
    created_at: '2026-12-27T09:00:00Z',
};
const base = '/clinic/50/expenses/12/documents';
function mount({ write = true, archived = false, empty = false } = {}) {
    const div = document.createElement('div');
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <ExpenseDocuments
                clinic={{ id: 50, name: 'Clinic' }}
                expense={{ id: 12, expense_no: 'E-012', title: 'Rent' }}
                documents={{
                    data: empty ? [] : [row],
                    current_page: 1,
                    last_page: 2,
                    prev_page_url: null,
                    next_page_url: base + '?page=2',
                    from: 1,
                    to: 20,
                    total: 21,
                    per_page: 20,
                }}
                filters={{
                    q: '',
                    type: '',
                    state: archived ? 'archived' : 'active',
                    sort: 'created_at',
                    dir: 'desc',
                }}
                canCreate={write}
                canUpdate={write}
            />,
        ),
    );
    return div;
}
const button = (div: HTMLElement, name: string) =>
    [...div.querySelectorAll('button')].find((b) => b.textContent === name);
const click = (el: HTMLElement | undefined) => act(() => el!.click());
const submit = (form: Element) =>
    act(() => {
        form.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true }),
        );
    });
afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = '';
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = 'ltr';
    inertia.errors = {};
});

describe('private expense documents', () => {
    it('sends a multipart upload, renders validation and clears the file picker on success', () => {
        inertia.errors = { file: 'Invalid file' };
        const div = mount();
        expect(div.textContent).toContain('Invalid file');
        const picker = div.querySelector<HTMLInputElement>('input[type=file]')!;
        expect(picker.accept).toBe('.pdf,.jpg,.jpeg,.png');
        expect(div.querySelector('[name=storage_key]')).toBeNull();
        submit(picker.form!);
        expect(inertia.post).toHaveBeenCalledWith(
            base,
            expect.objectContaining({ forceFormData: true }),
        );
        act(() => inertia.post.mock.calls[0][1].onSuccess());
        expect(div.querySelector('input[type=file]')).not.toBe(picker);
    });
    it('shows only an ID-based download to a viewer', () => {
        const div = mount({ write: false });
        expect(div.querySelector('a')?.getAttribute('href')).toBe(
            base + '/4/download',
        );
        expect(div.textContent).toContain('Sample member');
        for (const name of ['Change type', 'Upload', 'Archive', 'Restore'])
            expect(button(div, name)).toBeUndefined();
    });
    it('sends a type-only edit and renders action errors', () => {
        const div = mount();
        click(button(div, 'Change type'));
        const select = div.querySelector<HTMLSelectElement>('li select')!;
        select.value = 'receipt';
        submit(select.form!);
        expect(inertia.router.put).toHaveBeenCalledWith(
            base + '/4',
            { document_type: 'receipt' },
            expect.anything(),
        );
        click(button(div, 'Cancel'));
        click(button(div, 'Archive'));
        expect(inertia.router.delete).toHaveBeenCalledWith(
            base + '/4',
            expect.anything(),
        );
        act(() =>
            inertia.router.delete.mock.calls[0][1].onError({
                document: 'Held',
            }),
        );
        expect(div.querySelector('[role=alert]')?.textContent).toBe('Held');
    });
    it('hides archived downloads and offers restore', () => {
        const div = mount({ archived: true });
        expect(div.querySelector('li a')).toBeNull();
        expect(button(div, 'Change type')).toBeUndefined();
        click(button(div, 'Restore'));
        expect(inertia.router.post).toHaveBeenCalledWith(
            base + '/4/restore',
            {},
            expect.anything(),
        );
    });
    it('supports empty, searching, loading and paging states', () => {
        const div = mount({ empty: true });
        expect(div.textContent).toContain('No expense documents found.');
        const q = div.querySelector<HTMLInputElement>('input[type=search]')!;
        q.value = 'Sample';
        submit(q.form!);
        expect(inertia.router.get).toHaveBeenCalledWith(
            base,
            expect.objectContaining({ q: 'Sample', state: 'active' }),
            expect.anything(),
        );
        const options = inertia.router.get.mock.calls[0][2];
        act(() => options.onStart());
        expect(div.querySelector('main')?.getAttribute('aria-busy')).toBe(
            'true',
        );
        act(() => options.onFinish());
        click(button(div, 'Next'));
        expect(inertia.router.get).toHaveBeenLastCalledWith(
            base + '?page=2',
            {},
            expect.anything(),
        );
    });
    it.each(['fa-AF', 'ps-AF'])(
        'renders the %s labels and right-to-left layout',
        (locale) => {
            lang.direction = 'rtl';
            lang.messages = JSON.parse(
                readFileSync('lang/' + locale + '.json', 'utf8'),
            );
            const div = mount();
            expect(div.querySelector('main')?.dir).toBe('rtl');
            for (const key of [
                'Expense documents',
                'Upload document',
                'Invoice',
                'Contract document',
                'Download',
                'Change type',
            ]) {
                expect(lang.messages[key]).toBeTruthy();
                expect(div.textContent).toContain(lang.messages[key]);
            }
            expect(div.querySelector('nav span')?.getAttribute('dir')).toBe(
                'ltr',
            );
        },
    );
});

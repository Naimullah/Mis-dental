// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import Expenses from '@/pages/clinic/expenses/index';

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), visit: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    errors: {} as Record<string, string>,
}));
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');
    return {
        Head: () => null,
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
                clearErrors: vi.fn(),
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
    id: 8,
    expense_no: 'E-008',
    title: 'Rent',
    branch_id: 1,
    category_id: 5,
    account_id: 7,
    supplier_id: null,
    expense_date: '2026-12-26',
    description: 'Office',
    currency_code: 'AFN',
    amount: '125.1300',
    status: 'recorded',
    archived: false,
    actions: ['edit', 'approve', 'reject', 'void', 'archive'],
};
const admin = { view: [1], create: [1], update: [1] };
function mount(rows: unknown[] = [row], access = admin) {
    const div = document.createElement('div');
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = Expenses as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: 'Clinic' }}
                filters={{
                    q: '',
                    branch: 0,
                    category: 0,
                    state: 'all',
                    sort: 'expense_date',
                    dir: 'desc',
                }}
                expenses={{ data: rows, current_page: 1, last_page: 1 }}
                branches={[
                    { id: 1, name: 'Main', currency_code: 'AFN' },
                    { id: 2, name: 'Other', currency_code: 'JPY' },
                ]}
                categories={[
                    { id: 5, name: 'Rent', is_active: true },
                    { id: 6, name: 'Retired', is_active: false },
                ]}
                accounts={[{ id: 7, name: 'Building', is_active: true }]}
                suppliers={[]}
                currencies={{ AFN: 2, JPY: 0 }}
                access={access}
            />,
        ),
    );
    return div;
}
const button = (div: HTMLElement, name: string) =>
    [...div.querySelectorAll('button')].find((b) => b.textContent === name);
const click = (element: HTMLElement | undefined) => act(() => element!.click());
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

describe('expense workflow', () => {
    it('offers a scoped create form, field errors and a separate edit action', () => {
        inertia.errors = { expense_no: 'Already used' };
        const div = mount();
        expect(div.textContent).toContain('125.13 AFN');
        click(button(div, 'Record expense'));
        expect(div.textContent).toContain('Already used');
        expect(
            div.querySelectorAll('select[name=branch_id] option'),
        ).toHaveLength(1);
        expect(
            div.querySelector('select[name=category_id]')?.textContent,
        ).not.toContain('Retired');
        expect(
            div.querySelector('select[name=account_id]')?.textContent,
        ).toContain('Building');
        submit(div.querySelector('form')!);
        expect(inertia.post).toHaveBeenCalledWith(
            '/clinic/50/expenses',
            expect.anything(),
        );
        click(button(div, 'Cancel'));
        click(button(div, 'Edit'));
        expect(
            div.querySelector<HTMLInputElement>('input[name=expense_no]')
                ?.readOnly,
        ).toBe(true);
        submit(div.querySelector('form')!);
        expect(inertia.put).toHaveBeenCalledWith(
            '/clinic/50/expenses/8',
            expect.anything(),
        );
    });
    it('requires a reason and sends only the named workflow action', () => {
        const div = mount();
        expect(button(div, 'Pay')).toBeUndefined();
        click(button(div, 'Reject'));
        expect(
            div.querySelector<HTMLInputElement>('input[name=reason]')?.required,
        ).toBe(true);
        click(button(div, 'Cancel'));
        click(button(div, 'Approve'));
        submit(div.querySelector('article form')!);
        expect(inertia.router.visit).toHaveBeenCalledWith(
            '/clinic/50/expenses/8/approve',
            expect.objectContaining({ method: 'post', data: {} }),
        );
        const options = inertia.router.visit.mock.calls[0][1];
        act(() => options.onStart());
        expect(div.querySelector('main')?.getAttribute('aria-busy')).toBe(
            'true',
        );
        act(() => {
            options.onFinish();
            options.onError({ expense: 'Invalid move' });
        });
        expect(div.querySelector('[role=alert]')?.textContent).toBe(
            'Invalid move',
        );
    });
    it('only exposes actions supplied for the current state and permission', () => {
        const div = mount([{ ...row, archived: true, actions: ['restore'] }], {
            view: [1],
            create: [],
            update: [1],
        });
        expect(button(div, 'Record expense')).toBeUndefined();
        expect(button(div, 'Approve')).toBeUndefined();
        click(button(div, 'Restore'));
        submit(div.querySelector('article form')!);
        expect(inertia.router.visit).toHaveBeenCalledWith(
            '/clinic/50/expenses/8/restore',
            expect.objectContaining({ method: 'post' }),
        );
    });
    it('shows empty and denied states', () => {
        expect(mount([]).textContent).toContain('No expenses found.');
        expect(
            mount([], { view: [], create: [], update: [] }).querySelector(
                '[role=alert]',
            )?.textContent,
        ).toBe('Access denied');
    });
    it.each(['fa-AF', 'ps-AF'])(
        'renders labels right-to-left and keeps amounts left-to-right in %s',
        (locale) => {
            lang.messages = JSON.parse(
                readFileSync('lang/' + locale + '.json', 'utf8'),
            );
            lang.direction = 'rtl';
            const div = mount();
            expect(div.querySelector('main')?.dir).toBe('rtl');
            expect(div.querySelector('strong')?.dir).toBe('ltr');
            expect(div.textContent).toContain(lang.messages['Expenses']);
            click(button(div, lang.messages['Record expense']));
            expect(div.textContent).toContain(lang.messages['Expense account']);
            expect(
                div.querySelector<HTMLInputElement>('input[name=amount]')?.dir,
            ).toBe('ltr');
        },
    );
});

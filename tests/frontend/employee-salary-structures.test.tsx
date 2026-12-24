// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, describe, expect, it, vi } from 'vitest';
import EmployeeSalaryStructures from '@/pages/clinic/employee-salary-structures/index';

const state = vi.hoisted(() => ({
    translations: {} as Record<string, string>,
    direction: 'ltr',
    processing: false,
    errors: {} as Record<string, string>,
    router: { get: vi.fn(), delete: vi.fn(), patch: vi.fn() },
    form: { post: vi.fn(), put: vi.fn(), transform: vi.fn(), reset: vi.fn(), clearErrors: vi.fn(), setData: vi.fn() },
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    usePage: () => ({ props: state }),
    router: state.router,
    useForm: (data: object) => ({ data, ...state.form, processing: state.processing, errors: state.errors }),
}));

const person = { employee_no: 'E-001', first_name: 'Test', last_name: 'Person' };
const salary = {
    ...person, id: 8, employee_id: 7, approved: false, revision: 'r1',
    effective_from: '2026-01-01', effective_to: null,
    base_salary: '43210.5600', fixed_allowance: '876.0000', currency_code: 'AFN',
};
const props = {
    url: '/clinic/50/employee-salary-structures',
    clinic: { name: 'Test Clinic' },
    employees: [{ ...person, id: 7 }],
    filters: { q: null, archived: 0, on: null, currency: null, sort: 'effective_from', direction: 'desc' },
    rows: { data: [salary], total: 1, prev_page_url: null, next_page_url: null },
    can: { view: true, view_sensitive: true, create: true, update: true, approve: true, delete: true, restore: true },
    currencies: [{ code: 'AFN', minor_units: 2, is_active: true }],
};

afterEach(() => {
    state.translations = {};
    state.direction = 'ltr';
    state.processing = false;
    state.errors = {};
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

describe('clinic salary periods', () => {
    it.each(['en', 'fa-AF', 'ps-AF'])('renders %s with isolated numbers and translated actions', locale => {
        if (locale !== 'en') {
            state.translations = JSON.parse(readFileSync('lang/' + locale + '.json', 'utf8'));
            state.direction = 'rtl';
        }
        const html = renderToStaticMarkup(<EmployeeSalaryStructures {...props} />);
        expect(html).toContain('dir="' + state.direction + '"');
        expect(html).toContain('<bdi dir="ltr">43210.5600</bdi>');
        for (const key of ['Salary structures', 'New salary period', 'Base salary', 'Fixed allowance', 'Archive', 'Approve']) {
            const label = locale === 'en' ? key : state.translations[key];
            expect(label).toBeTruthy();
            expect(html).toContain(label);
        }
    });

    it('never renders amounts or actions without sensitive access', () => {
        const html = renderToStaticMarkup(<EmployeeSalaryStructures {...props} can={{ ...props.can, view_sensitive: false }} />);
        expect(html).toContain('E-001');
        for (const text of ['43210', '876.00', 'Base salary', 'New salary period', '>Edit<', '>Approve<', '>Archive<']) {
            expect(html).not.toContain(text);
        }
        const denied = renderToStaticMarkup(<EmployeeSalaryStructures {...props} can={{ ...props.can, view: false }} />);
        expect(denied).toContain('Access denied');
        expect(denied).not.toContain('E-001');
    });

    it('shows loading, empty and pagination states', () => {
        state.processing = true;
        const html = renderToStaticMarkup(<EmployeeSalaryStructures {...props}
            rows={{ ...props.rows, data: [], total: 0, prev_page_url: props.url }} />);
        expect(html).toContain('Loading…');
        expect(html).toContain('No salary periods found.');
        expect(html).toContain('Previous');
    });

    it('routes create, edit, approve, archive and restore with the correct revision', async () => {
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        vi.stubGlobal('confirm', vi.fn(() => true));
        const el = document.createElement('div');
        const root = createRoot(el);
        const click = async (label: string) => {
            const button = Array.from(el.querySelectorAll('button')).find(b => b.textContent === label);
            expect(button).toBeDefined();
            await act(async () => button!.click());
        };
        const submit = async () => {
            await act(async () => {
                el.querySelector('#salary-editor')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            });
        };
        try {
            state.errors = { effective_from: 'Overlapping dates' };
            await act(async () => root.render(<EmployeeSalaryStructures {...props} />));
            await click('New salary period');
            expect(el.textContent).toContain('Overlapping dates');
            await submit();
            expect(state.form.post).toHaveBeenCalledWith(props.url, expect.anything());
            await click('Cancel');
            await click('Edit');
            await submit();
            const url = props.url + '/8';
            expect(state.form.put).toHaveBeenCalledWith(url, expect.anything());
            expect(state.form.transform.mock.calls.at(-1)![0]({ employee_id: '7' })).toEqual({ revision: 'r1' });
            await click('Cancel');
            await click('Approve');
            expect(state.router.patch).toHaveBeenCalledWith(url + '/approve', { revision: 'r1' }, expect.anything());
            await click('Archive');
            expect(state.router.delete).toHaveBeenCalledWith(url, expect.objectContaining({ data: { revision: 'r1' } }));
            await act(async () => root.render(<EmployeeSalaryStructures {...props} filters={{ ...props.filters, archived: 1 }} />));
            expect(el.textContent).not.toContain('New salary period');
            await click('Restore');
            expect(state.router.patch).toHaveBeenCalledWith(url + '/restore', { revision: 'r1' }, expect.anything());
        } finally {
            await act(async () => root.unmount());
        }
    });
});

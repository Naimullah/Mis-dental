// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import TaxRegistrationsIndex from '@/pages/clinic/legal-entity-tax-registrations/index';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const calls = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
    reset: vi.fn(),
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: calls,
    usePage: () => ({ props: { translations: {}, direction: 'ltr' } }),
    useForm: (data: Record<string, string>) => ({
        ...calls,
        data,
        processing: false,
        setData: vi.fn(),
        errors: {
            tax_number: 'Enter a tax number.',
            valid_until: 'Date conflict.',
        },
    }),
}));

const entity = {
    id: 8,
    legal_name: 'Local entity',
    registration_status: 'registered' as const,
};
const record = {
    id: 7,
    clinic_id: 50,
    legal_entity_id: 8,
    legal_entity: entity,
    tax_type: 'vat',
    valid_from: '2021-01-01',
    valid_until: null,
};
const url = '/clinic/50/legal-entity-tax-registrations';
let root: ReturnType<typeof createRoot>;

function mount(
    abilities = { view: true, create: true, update: true },
    empty = false,
) {
    const div = document.createElement('div');
    document.body.append(div);
    root = createRoot(div);
    act(() =>
        root.render(
            <TaxRegistrationsIndex
                clinic={{ id: 50, name: 'Clinic' }}
                eligibleEntities={[entity]}
                abilities={abilities}
                registrations={{
                    data: empty ? [] : [record],
                    total: empty ? 0 : 1,
                    per_page: 25,
                    current_page: 1,
                    last_page: 1,
                    from: 1,
                    to: 1,
                    next_page_url: null,
                    prev_page_url: null,
                }}
                filters={{
                    q: '',
                    status: '',
                    sort: 'valid_from',
                    dir: 'desc',
                    per_page: 25,
                }}
            />,
        ),
    );
}

const button = (text: string) =>
    [...document.querySelectorAll('button')].find(
        (item) => item.textContent === text,
    );
function submit(selector: string) {
    act(() => {
        document
            .querySelector(selector)!
            .dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );
    });
}

afterEach(() => {
    if (root) act(() => root.unmount());
    document.body.innerHTML = '';
    vi.clearAllMocks();
});

it('limits creation to the clinic route, displays errors and clears the masked number on completion', () => {
    mount({ view: true, create: true, update: false });
    expect(button('End tax registration')).toBeUndefined();
    act(() => button('Add tax registration')!.click());
    const form = document.querySelector('[role=dialog] form')!;
    const secret = form.querySelector<HTMLInputElement>(
        'input[type=password]',
    )!;
    expect(secret.dir).toBe('ltr');
    expect(secret.maxLength).toBe(255);
    expect(form.textContent).toContain('Enter a tax number.');
    const select = form.querySelector('select')!;
    act(() => {
        select.value = '8';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    submit('[role=dialog] form');
    expect(calls.post).toHaveBeenCalledWith(url + '/8', expect.anything());
    calls.post.mock.calls[0][1].onFinish();
    expect(calls.reset).toHaveBeenCalledWith('tax_number');
});

it('allows an end date only and shows the submitted record context', () => {
    mount({ view: true, create: false, update: true });
    expect(button('Add tax registration')).toBeUndefined();
    act(() => button('End tax registration')!.click());
    const form = document.querySelector('[role=dialog] form')!;
    expect(form.textContent).toContain('Local entity');
    expect(form.textContent).toContain('Date conflict.');
    expect(form.querySelectorAll('input')).toHaveLength(1);
    expect(form.querySelector('input')?.min).toBe('2021-01-01');
    submit('[role=dialog] form');
    expect(calls.patch).toHaveBeenCalledWith(
        url + '/8/7/close',
        expect.anything(),
    );
});

it('shows empty, read-only and loading states without a clinic switcher', () => {
    mount({ view: true, create: false, update: false }, true);
    expect(document.body.textContent).toContain('No tax registrations found.');
    expect(document.body.textContent).toContain('Read-only');
    expect(document.querySelector('[name=clinic]')).toBeNull();
    submit('form');
    expect(calls.get.mock.calls[0][0]).toBe(url);
    const options = calls.get.mock.calls[0][2];
    act(() => options.onStart());
    expect(document.querySelector('[role=status]')?.textContent).toBe(
        'Loading…',
    );
    act(() => options.onFinish());
    expect(document.querySelector('[role=status]')).toBeNull();
});

it('denies access without rendering the list', () => {
    mount({ view: false, create: false, update: false });
    expect(document.querySelector('[role=alert]')?.textContent).toBe(
        'Access denied',
    );
    expect(document.querySelector('table')).toBeNull();
});

it('has Dari and Pashto messages for the page and both forms', () => {
    const source = readFileSync(
        'resources/js/pages/clinic/legal-entity-tax-registrations/index.tsx',
        'utf8',
    );
    const keys = [...source.matchAll(/\bt\(\s*'([^']+)'/g)].map(
        (match) => match[1],
    );
    expect(keys.length).toBeGreaterThan(20);
    for (const messages of [dari, pashto]) {
        for (const key of [...keys, 'Legal name', 'Actions']) {
            expect((messages as Record<string, string>)[key], key).toBeTruthy();
        }
    }
});

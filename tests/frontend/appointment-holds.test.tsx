// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import type { ComponentProps } from 'react';
import { createRoot } from 'react-dom/client';
import {
    afterAll,
    afterEach,
    beforeAll,
    describe,
    expect,
    it,
    vi,
} from 'vitest';
import AppointmentHolds from '@/pages/clinic/appointment-holds/index';

const router = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
}));
const page = vi.hoisted(() => ({
    props: { direction: 'ltr', translations: {} as Record<string, string> },
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router,
    usePage: () => page,
}));

type Props = ComponentProps<typeof AppointmentHolds>;
const base = '/clinics/4/branches/8/appointment-holds';
const first = {
    id: 1,
    patient: 'Demo Patient',
    patient_no: 'PT-100',
    dentist: 'Demo Dentist',
    room_code: 'R-1',
    status: 'held' as const,
    archived: false,
    due: false,
    can_convert: true,
    starts_at: '2030-01-03T08:30:00+04:30',
    ends_at: '2030-01-03T09:00:00+04:30',
    expires_at: '2030-01-02T09:30:00+04:30',
};
const props: Props = {
    base,
    branch: { id: 8, name: 'Main branch' },
    time_zone: 'Asia/Kabul',
    server_now: '2030-01-02T04:30:00Z',
    abilities: { view: true, create: true, update: true, convert: true },
    filters: {},
    options: {
        patients: [
            { id: 1, name: first.patient, patient_no: first.patient_no },
        ],
        dentists: [{ id: 2, name: first.dentist }],
        rooms: [{ id: 3, name: 'Room 1', code: 'R-1' }],
        services: [{ id: 4, name: 'Checkup' }],
    },
    holds: {
        data: [
            first,
            { ...first, id: 2, due: true },
            { ...first, id: 3, status: 'released' },
            { ...first, id: 4, status: 'expired', archived: true },
            { ...first, id: 5, status: 'converted' },
        ],
        per_page: 10,
        total: 15,
        current_page: 1,
        last_page: 2,
        from: 1,
        to: 10,
        next_page_url: base + '?page=2',
        prev_page_url: null,
    },
};

let root: ReturnType<typeof createRoot>;
beforeAll(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
});
afterAll(() => {
    vi.unstubAllGlobals();
});
function mount(overrides: Partial<Props> = {}, locale = 'en') {
    page.props.direction = locale === 'en' ? 'ltr' : 'rtl';
    page.props.translations =
        locale === 'en'
            ? {}
            : JSON.parse(readFileSync('lang/' + locale + '.json', 'utf8'));
    const container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    act(() => root.render(<AppointmentHolds {...props} {...overrides} />));
}
function click(label: string, parent: ParentNode = document) {
    const button = [...parent.querySelectorAll('button')].find(
        (b) => b.textContent === label,
    );
    expect(button, label).toBeDefined();
    act(() => button!.click());
}
function input(name: string, value: string) {
    const el = document.querySelector<HTMLInputElement | HTMLSelectElement>(
        '[name="' + name + '"]',
    )!;
    el.value = value;
    el.dispatchEvent(new Event('change', { bubbles: true }));
}
function submit(parent: ParentNode = document) {
    act(() => {
        parent
            .querySelector('form')!
            .dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );
    });
}
function dialog() {
    return document.querySelector<HTMLElement>('[role="dialog"]')!;
}

afterEach(() => {
    act(() => root.unmount());
    document.body.replaceChildren();
    vi.clearAllMocks();
    vi.useRealTimers();
});

describe('Appointment holds', () => {
    it('only offers actions for the current state and session', () => {
        mount();
        const rows = document.querySelectorAll('li');
        const labels = [...rows].map((row) =>
            [...row.querySelectorAll('button')].map((b) => b.textContent),
        );
        expect(labels).toEqual([
            ['Convert to appointment', 'Release hold'],
            ['Expire'],
            ['Archive'],
            ['Restore'],
            [],
        ]);
        expect(rows[0].textContent).toContain('2030-01-03 08:30 – 09:00');
        expect(document.body.innerHTML).not.toContain('hold_token');
    });
    it('submits only the six creation fields and keeps the editor on validation errors', () => {
        mount();
        click('New hold');
        input('patient_id', '1');
        input('dentist_id', '2');
        input('room_id', '3');
        input('starts_at_local', '2030-01-03T08:30');
        submit(dialog());
        expect(router.post).toHaveBeenCalledWith(
            base,
            {
                patient_id: '1',
                dentist_id: '2',
                room_id: '3',
                starts_at_local: '2030-01-03T08:30',
                duration_minutes: '30',
                hold_minutes: '30',
            },
            expect.any(Object),
        );
        const cb = router.post.mock.calls[0][2];
        act(() => {
            cb.onStart();
        });
        expect(dialog().querySelector('form')?.getAttribute('aria-busy')).toBe(
            'true',
        );
        act(() => {
            cb.onError({ room_id: 'Choose another room.' });
            cb.onFinish();
        });
        expect(dialog().querySelector('[role="alert"]')?.textContent).toContain(
            'Choose another room.',
        );
        expect(
            document.querySelector<HTMLSelectElement>('[name="room_id"]')
                ?.value,
        ).toBe('3');
    });
    it.each([
        ['Convert to appointment', '1/convert'],
        ['Release hold', '1/release'],
        ['Expire', '2/expire'],
        ['Archive', '3/archive'],
        ['Restore', '4/restore'],
    ])('confirms %s with a named action', (label, suffix) => {
        mount();
        click(label);
        expect(router.patch).not.toHaveBeenCalled();
        if (suffix === '1/convert') input('clinic_service_id', '4');
        submit(dialog());
        expect(router.patch).toHaveBeenCalledWith(
            base + '/' + suffix,
            suffix === '1/convert' ? { clinic_service_id: '4' } : {},
            expect.any(Object),
        );
        act(() => {
            router.patch.mock.calls[0][2].onSuccess();
        });
        expect(dialog()).toBeNull();
    });
    it('blocks stale conversion when a hold expires with the dialog open', () => {
        vi.useFakeTimers();
        mount({ server_now: '2030-01-02T04:59:59Z' });
        click('Convert to appointment');
        act(() => {
            vi.advanceTimersByTime(2000);
        });
        expect(dialog().textContent).toContain('This hold has expired.');
        submit(dialog());
        expect(router.patch).not.toHaveBeenCalled();
    });
    it('sends search, status, date, sort and page size, preserving applied filters on page changes', () => {
        mount({ filters: { q: 'Demo' } });
        input('status', 'held');
        input('date', '2030-01-03');
        input('sort', 'expires_at');
        input('dir', 'desc');
        submit();
        expect(router.get).toHaveBeenCalledWith(
            base,
            {
                q: 'Demo',
                date: '2030-01-03',
                status: 'held',
                sort: 'expires_at',
                dir: 'desc',
                per_page: '10',
            },
            expect.any(Object),
        );
        click('Next');
        expect(router.get).toHaveBeenLastCalledWith(
            base,
            { q: 'Demo', page: 2 },
            expect.any(Object),
        );
        click('Reset');
        expect(router.get).toHaveBeenLastCalledWith(
            base,
            {},
            expect.any(Object),
        );
    });
    it('keeps viewer access read only', () => {
        mount({
            abilities: {
                view: true,
                create: false,
                update: false,
                convert: false,
            },
        });
        expect(document.querySelector('li button')).toBeNull();
        expect(document.body.textContent).not.toContain('New hold');
    });
    it('hides patient data when access is denied', () => {
        mount({ abilities: { ...props.abilities, view: false } });
        expect(document.querySelector('[role="alert"]')).toBeTruthy();
        expect(document.body.textContent).not.toContain(first.patient);
    });
    it('shows the empty state', () => {
        mount({ holds: { ...props.holds, data: [], total: 0, last_page: 1 } });
        expect(document.body.textContent).toContain(
            'No appointment holds found.',
        );
    });
    it.each(['fa-AF', 'ps-AF'])(
        'renders localized RTL rows and the booking form in %s',
        (locale) => {
            mount({}, locale);
            const t = page.props.translations;
            expect(document.querySelector('main')?.dir).toBe('rtl');
            expect(document.body.textContent).toContain(t['Appointment holds']);
            expect(document.body.textContent).toContain(
                t['Convert to appointment'],
            );
            expect(document.querySelector('bdi[dir="ltr"]')?.textContent).toBe(
                'Asia/Kabul',
            );
            click(t['New hold']);
            expect(dialog().dir).toBe('rtl');
            expect(dialog().textContent).toContain(t['Hold slot']);
            expect(
                dialog().querySelector<HTMLInputElement>(
                    '[name="starts_at_local"]',
                )?.dir,
            ).toBe('ltr');
        },
    );
});

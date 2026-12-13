import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import BranchWorkingHoursIndex from '@/pages/platform/tenants/clinics/branches/working-hours/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { put: vi.fn() },
    setLayoutProps: vi.fn(),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: 'ltr',
        t: (message: string, params: Record<string, string | number> = {}) =>
            Object.entries(params).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
    }),
}));

const weekdays = [
    { value: 0, label: 'Monday' },
    { value: 1, label: 'Tuesday' },
    { value: 2, label: 'Wednesday' },
    { value: 3, label: 'Thursday' },
    { value: 4, label: 'Friday' },
    { value: 5, label: 'Saturday' },
    { value: 6, label: 'Sunday' },
];

const base = {
    clinic: { id: 1, name: 'Smile Dental' },
    branch: { id: 2, name: 'Main', time_zone: 'Asia/Kabul' },
    branchWorkingHoursUrl:
        '/platform/tenants/clinics/1/branches/2/working-hours',
    weekdays,
    shifts: [
        { weekday: 0, shift_no: 1, opens_at: '08:00', closes_at: '12:00' },
    ],
    maxShifts: 4,
    canManage: true,
};

describe('branch working hours page', () => {
    it('shows every weekday, the time zone and editing controls for managers', () => {
        const html = renderToStaticMarkup(
            <BranchWorkingHoursIndex {...base} />,
        );
        for (const day of weekdays) {
            expect(html).toContain(day.label);
        }
        expect(html).toContain('Asia/Kabul');
        expect(html).toContain('value="08:00"');
        expect(html).toContain('Add shift');
        expect(html).toContain('Remove shift');
        expect(html).toContain('Closed all day');
        expect(html).toContain('Save');
    });

    it('is read only without manage access and warns when the branch has no time zone', () => {
        const html = renderToStaticMarkup(
            <BranchWorkingHoursIndex
                {...base}
                canManage={false}
                branch={{ ...base.branch, time_zone: null }}
            />,
        );
        expect(html).toContain('08:00');
        expect(html).toContain('no time zone yet');
        expect(html).not.toContain('Add shift');
        expect(html).not.toContain('Remove shift');
        expect(html).not.toContain('type="time"');
    });

    it('hides the add button for a day that already has the maximum shifts', () => {
        const shifts = [0, 1, 2, 3].map((i) => ({
            weekday: 0,
            shift_no: i + 1,
            opens_at: `0${i * 2}:00`,
            closes_at: `0${i * 2}:30`,
        }));
        const html = renderToStaticMarkup(
            <BranchWorkingHoursIndex {...base} shifts={shifts} />,
        );
        // Monday is full, the other six days still offer it.
        expect(html.match(/Add shift/g)).toHaveLength(6);
    });
});

// @vitest-environment happy-dom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import ClinicSettings from '@/pages/platform/tenants/clinic-settings/show';

const state = vi.hoisted(() => ({
    direction: 'ltr',
    translations: {} as Record<string, string>,
    put: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');
    return {
        Head: () => null,
        Link: 'a',
        usePage: () => ({ props: state }),
        useForm: (defaults: Record<string, unknown>) => {
            const [data, update] = useState(defaults);
            return {
                data,
                errors: {},
                processing: false,
                setData: (field: string, value: unknown) =>
                    update((previous) => ({ ...previous, [field]: value })),
                put: (url: string) => state.put(url, data),
            };
        },
    };
});

const props = {
    clinic: { id: 7, code: 'FIXTURE', name: 'Synthetic Clinic' },
    settings: {
        online_booking_enabled: false,
        patient_portal_enabled: false,
        cross_branch_patient_access_enabled: false,
        require_patient_grant: true,
        appointment_buffer_minutes: 0,
        default_dental_numbering_code: 'fdi',
        default_paper_size: 'A4',
    },
    numberingSystems: [{ code: 'fdi', name: 'FDI', localized_name: null }],
    paperSizes: ['A4'],
    canManage: true,
};

it.each([
    ['ltr', 'Cross-branch patient access'],
    ['rtl', 'دسترسی به مریضان میان شعبه‌ها'],
    ['rtl', 'د څانګو ترمنځ د ناروغانو لاسرسی'],
])(
    'renders the localized setting for %s and omits save for read-only users',
    (direction, label) => {
        Object.assign(state, {
            direction,
            translations: { 'Cross-branch patient access': label },
        });
        const markup = renderToStaticMarkup(
            <ClinicSettings {...props} canManage={false} />,
        );
        expect(markup).toContain(`dir="${direction}"`);
        expect(markup).toContain(label);
        expect(markup).not.toContain('type="submit"');
        expect(markup).not.toContain(
            'aria-describedby="cross-branch-patient-explanation"',
        );
        expect(markup).toContain('Disabled');
    },
);

it.each([
    [false, 'Enable cross-branch patient access?'],
    [true, 'Disable cross-branch patient access?'],
])(
    'confirms a change from %s before submitting the selected clinic',
    (enabled, prompt) => {
        Object.assign(globalThis, { IS_REACT_ACT_ENVIRONMENT: true });
        state.put.mockClear();
        const confirm = vi
            .fn()
            .mockReturnValueOnce(false)
            .mockReturnValueOnce(true);
        vi.stubGlobal('confirm', confirm);
        const container = document.createElement('div');
        document.body.append(container);
        const root = createRoot(container);
        try {
            act(() =>
                root.render(
                    <ClinicSettings
                        {...props}
                        settings={{
                            ...props.settings,
                            cross_branch_patient_access_enabled: enabled,
                        }}
                    />,
                ),
            );
            const checkbox = container.querySelector<HTMLInputElement>(
                'input[aria-describedby="cross-branch-patient-explanation"]',
            );
            const form = container.querySelector('form');
            if (!checkbox || !form)
                throw new Error('Clinic setting or form missing');
            expect(checkbox.checked).toBe(enabled);
            act(() => checkbox.click());
            const submit = () => {
                form.dispatchEvent(
                    new Event('submit', { bubbles: true, cancelable: true }),
                );
            };
            act(submit);
            expect(confirm).toHaveBeenCalledWith(prompt);
            expect(state.put).not.toHaveBeenCalled();
            act(submit);
            expect(state.put).toHaveBeenCalledWith(
                '/platform/tenants/clinic-settings/7',
                expect.objectContaining({
                    cross_branch_patient_access_enabled: !enabled,
                }),
            );
        } finally {
            act(() => root.unmount());
            container.remove();
            vi.unstubAllGlobals();
            Object.assign(globalThis, { IS_REACT_ACT_ENVIRONMENT: false });
        }
    },
);

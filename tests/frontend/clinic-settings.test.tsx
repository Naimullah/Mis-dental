import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import ClinicSettingsShow from '@/pages/platform/tenants/clinic-settings/show';

const page = vi.hoisted(() => ({
    props: { translations: {}, direction: 'ltr' },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    usePage: () => page,
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
}));

describe('clinic settings form', () => {
    it.each([
        ['ltr', {}, true],
        ['rtl', dari, true],
        ['rtl', pashto, false],
    ] as const)(
        'renders %s with permission-limited controls',
        (direction, translations, canManage) => {
            page.props = { direction, translations };
            const html = renderToStaticMarkup(
                <ClinicSettingsShow
                    clinic={{ id: 1, code: 'KBL-01', name: 'Clinic' }}
                    settings={{
                        online_booking_enabled: false,
                        patient_portal_enabled: false,
                        cross_branch_patient_access_enabled: false,
                        require_patient_grant: true,
                        appointment_buffer_minutes: 0,
                        default_dental_numbering_code: 'fdi',
                        default_paper_size: 'A4',
                    }}
                    numberingSystems={[
                        {
                            code: 'fdi',
                            name: 'FDI (ISO 3950)',
                            localized_name: null,
                        },
                    ]}
                    paperSizes={['A4', 'Letter']}
                    canManage={canManage}
                />,
            );
            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain(
                translate(translations, 'Patient access safeguards'),
            );
            expect(
                html.match(
                    /<input[^>]*disabled=""[^>]*type="checkbox"|<input[^>]*type="checkbox"[^>]*disabled=""/g,
                ),
            ).toHaveLength(2);
            expect(html.includes('type="submit"')).toBe(canManage);
            expect(html.includes('<fieldset disabled=""')).toBe(!canManage);
        },
    );
});

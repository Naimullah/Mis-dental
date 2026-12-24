import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicPatients from '@/pages/clinic/patients/index';
import PatientEditor from '@/pages/clinic/patients/editor';
import PatientProfile from '@/pages/clinic/patients/show';
import type { Patient } from '@/pages/clinic/patients/patient-fields';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: {},
    useForm: (data: object) => ({
        data,
        errors: { first_name: 'Required name' },
    }),
    usePage: () => ({
        props: {
            direction: 'rtl',
            locale: 'fa-AF',
            translations: {
                Patients: 'مریضان',
                'Patient profile': 'پروفایل مریض',
            },
        },
    }),
}));

const context = {
    base: '/clinics/50/branches/1/patients',
    branchName: 'Fixture branch',
    canCreate: true,
    canUpdate: true,
    canViewSensitive: true,
};
const patient: Patient = {
    id: 10,
    patient_no: 'PT-000001',
    first_name: 'Fixture Name',
    birth_date: '1990-03-04',
    status: 'active',
    created_at: '2026-12-07T00:00:00Z',
};

describe('Patients registry and profile', () => {
    it('renders localized RTL registry controls without exposing names to registry-only readers', () => {
        const html = renderToStaticMarkup(
            <ClinicPatients
                {...context}
                canCreate={false}
                canViewSensitive={false}
                patients={{
                    data: [patient],
                    prev_page_url: null,
                    next_page_url: '?page=2',
                }}
                filters={{ sort: 'patient_no', direction: 'asc' }}
            />,
        );
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('مریضان');
        expect(html).toContain('PT-000001');
        expect(html).toContain('?page=2');
        expect(html).not.toContain('Fixture Name');
        expect(html).not.toContain('/register');
    });

    it.each(['documents', 'addresses', 'contacts', 'conditions', 'allergies', 'methods', 'reviews', 'medications'])(
        'preserves the %s destination when selecting a patient',
        (section) => {
            const html = renderToStaticMarkup(
                <ClinicPatients {...context} filters={{ section }} sectionTitle="Patient contacts"
                    patients={{ data: [patient], prev_page_url: null, next_page_url: null }} />,
            );
            expect(html).toContain('name="section"');
            expect(html).toContain(context.base + '/10' + (section === 'medications' ? '/medications' : '?section=' + section));
        },
    );

    it('offers named lifecycle actions for mutable records and none for deceased profiles', () => {
        const mutable = renderToStaticMarkup(
            <PatientProfile {...context} patient={patient} />,
        );
        expect(mutable).toContain('پروفایل مریض');
        expect(mutable).toContain('Deactivate');
        expect(mutable).toContain('Mark deceased');
        expect(mutable).toContain('/edit');
        const terminal = renderToStaticMarkup(
            <PatientProfile
                {...context}
                canViewSensitive={false}
                patient={{ ...patient, status: 'deceased' }}
            />,
        );
        expect(terminal).toContain('Deceased');
        expect(terminal).not.toContain('/edit');
        expect(terminal).not.toContain('Mark deceased');
        expect(terminal).not.toContain('1990-03-04');
    });

    it('shows form validation and only the editable patient fields', () => {
        const html = renderToStaticMarkup(
            <PatientEditor
                {...context}
                patient={patient}
                genders={[]}
                preferredLocales={[]}
            />,
        );
        expect(html).toContain('Required name');
        expect(html).toContain('1990-03-04');
        expect(html).toContain('Birth date precision');
        expect(html).not.toContain('PT-000001');
    });
});

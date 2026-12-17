import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import PatientContacts from '@/components/patients/patient-contacts';
import type { PatientContactPage } from '@/components/patients/patient-contacts';

const shared = vi.hoisted(() => ({
    direction: 'ltr',
    translations: {} as Record<string, string>,
}));

vi.mock('@inertiajs/react', () => ({
    router: {},
    useForm: (data: object) => ({ data, errors: {} }),
    usePage: () => ({ props: shared }),
}));

const contacts: PatientContactPage = {
    data: [
        {
            id: 3,
            contact_name: 'زرمینه احمدی',
            relationship: 'sibling',
            contact_type: 'relative',
            phone: '+93700123456',
            email: 'z@example.invalid',
            is_emergency: true,
            is_primary: true,
            removed: false,
        },
    ],
    prev_page_url: null,
    next_page_url: '?pc_page=2',
};

function render(props: Partial<Parameters<typeof PatientContacts>[0]> = {}) {
    return renderToStaticMarkup(
        <PatientContacts
            path="/clinics/50/branches/1/patients/10"
            contacts={contacts}
            filters={{}}
            editable
            {...props}
        />,
    );
}

describe('Patient contacts', () => {
    it('shows the contact with numbers and addresses left to right, flags and actions', () => {
        shared.direction = 'rtl';
        shared.translations = {
            'Contacts and emergency contacts': 'تماس‌ها و تماس‌های اضطراری',
            Sibling: 'برادر یا خواهر',
            Emergency: 'اضطراری',
        };
        const html = render();
        expect(html).toContain('تماس‌ها و تماس‌های اضطراری');
        expect(html).toContain('زرمینه احمدی');
        expect(html).toContain('برادر یا خواهر');
        expect(html).toContain('اضطراری');
        expect(html).toContain(
            '<bdi dir="ltr" class="me-3">+93700123456</bdi>',
        );
        expect(html).toContain('z@example.invalid');
        expect(html).toContain('(Primary contact)');
        expect(html).toContain('Add contact');
        expect(html).toContain('Edit');
        expect(html).toContain('Remove');
        expect(html).toContain('Next');
    });

    it('offers no change controls for readers and closed records', () => {
        shared.direction = 'ltr';
        shared.translations = {};
        const html = render({ editable: false });
        expect(html).toContain('زرمینه احمدی');
        expect(html).not.toContain('Add contact');
        expect(html).not.toContain('>Edit<');
        expect(html).not.toContain('>Remove<');
    });

    it('offers only restore for removed rows and states when nothing matches', () => {
        const removed = render({
            filters: { pc_removed: '1' },
            contacts: {
                data: [{ ...contacts.data[0], removed: true }],
                prev_page_url: null,
                next_page_url: null,
            },
        });
        expect(removed).toContain('Restore');
        expect(removed).not.toContain('>Remove<');
        expect(removed).toContain('checked');
        expect(
            render({
                contacts: {
                    data: [],
                    prev_page_url: null,
                    next_page_url: null,
                },
            }),
        ).toContain('No contacts found.');
    });
});

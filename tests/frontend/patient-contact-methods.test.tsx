import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ContactMethods from '@/components/patients/contact-methods';
import type { ContactPage } from '@/components/patients/contact-methods';

const shared = vi.hoisted(() => ({
    direction: 'ltr',
    translations: {} as Record<string, string>,
}));

vi.mock('@inertiajs/react', () => ({
    router: {},
    useForm: (data: object) => ({ data, errors: {} }),
    usePage: () => ({ props: shared }),
}));

const contacts: ContactPage = {
    data: [
        {
            id: 3,
            method_type: 'phone',
            value: '0700 123 456',
            is_primary: true,
            verified: false,
            removed: false,
        },
    ],
    prev_page_url: null,
    next_page_url: '?contacts_page=2',
};

function render(props: Partial<Parameters<typeof ContactMethods>[0]> = {}) {
    return renderToStaticMarkup(
        <ContactMethods
            path="/clinics/50/branches/1/patients/10"
            contacts={contacts}
            filters={{}}
            editable
            {...props}
        />,
    );
}

describe('Patient contact methods', () => {
    it('shows the value left to right with its type, primary mark and actions', () => {
        shared.direction = 'rtl';
        shared.translations = { 'Contact methods': 'روش‌های تماس' };
        const html = render();
        expect(html).toContain('روش‌های تماس');
        expect(html).toContain('<bdi dir="ltr"');
        expect(html).toContain('0700 123 456');
        expect(html).toContain('Primary');
        expect(html).toContain('Add contact method');
        expect(html).toContain('Edit');
        expect(html).toContain('Remove');
        expect(html).toContain('Next');
    });

    it('offers no change controls for readers and closed records', () => {
        shared.direction = 'ltr';
        shared.translations = {};
        const html = render({ editable: false });
        expect(html).toContain('0700 123 456');
        expect(html).not.toContain('Add contact method');
        expect(html).not.toContain('>Edit<');
        expect(html).not.toContain('>Remove<');
    });

    it('offers only restore for removed rows and states when nothing matches', () => {
        const removed = render({
            filters: { contact_removed: '1' },
            contacts: {
                data: [{ ...contacts.data[0], removed: true }],
                prev_page_url: null,
                next_page_url: null,
            },
        });
        expect(removed).toContain('Restore');
        expect(removed).not.toContain('>Remove<');

        expect(
            render({
                contacts: {
                    data: [],
                    prev_page_url: null,
                    next_page_url: null,
                },
            }),
        ).toContain('No contact methods found.');
    });
});

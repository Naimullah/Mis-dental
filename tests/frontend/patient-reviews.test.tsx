import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import PatientReviews from '@/pages/portal/patient-reviews/index';

vi.mock('@inertiajs/react', () => ({ Head: () => null, router: {} }));
vi.mock('@/lib/i18n', () => ({ useTrans: () => ({ direction: 'rtl', t: (key: string) => key }) }));

const row = { id: 21, rating: 4, moderation_status: 'pending' as const, authored_locale_code: 'en',
    created_at: '2027-01-02', deleted_at: null, review_text: 'private detail' };

function render(abilities: Record<string, boolean>, consents: number[], data = [row]) {
    return renderToStaticMarkup(<PatientReviews base="/reviews" abilities={abilities} consents={consents}
        filters={{}} locales={['en']} reviews={{ data, current_page: 1, last_page: 2 }} />);
}

it('keeps text and moderation decisions off the list', () => {
    const html = render({ view: true, create: true }, [1]);
    expect(html).toContain('dir="rtl"');
    expect(html).toContain('#21');
    expect(html).toContain('Write a review');
    expect(html).not.toContain('private detail');
    expect(html).not.toContain('>Publish<');
});

it('shows missing consent and an empty list', () => {
    const html = render({ view: true, create: true }, [], []);
    expect(html).toContain('A valid review consent is required.');
    expect(html).toContain('No matching reviews.');
});

it('keeps the moderator queue separate', () => {
    const html = render({ view: true, moderate: true }, []);
    expect(html).toContain('Review moderation');
    expect(html).not.toContain('Write a review');
});

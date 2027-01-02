import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import TutorialProgressIndex from '@/pages/platform/tenants/tutorial-progress/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: {},
    setLayoutProps: vi.fn(),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (key: string) => key, direction: 'rtl', locale: 'fa-AF' }),
}));

const row = { id: 2, user_id: 3, name: 'Demo', step_code: 'intro', completed_at: null, deleted_at: null };
function render(manage = true, data: (Omit<typeof row, 'deleted_at' | 'completed_at'> & {
    completed_at: string | null;
    deleted_at: string | null;
})[] = [row]) {
    return renderToStaticMarkup(
        <TutorialProgressIndex
            clinicId={5}
            abilities={{ view: true, create: manage, update: manage, archive: manage, restore: manage }}
            rows={{ data, current_page: 1, last_page: 1, from: 1, to: 1, total: data.length,
                per_page: 15, prev_page_url: null, next_page_url: null }}
            filters={{}}
            protectedCodes={['welcome']}
            members={[]}
            codes={[]}
        />,
    );
}

describe('Tutorial progress', () => {
    it('shows RTL, empty and read-only states', () => {
        expect(render(false, [])).toContain('No tutorial progress found.');
        const html = render(false);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Demo');
        expect(html).not.toMatch(/Add progress|Mark complete|>Archive<|>Restore</);
    });

    it('limits actions to eligible records', () => {
        expect(render()).toContain('Mark complete');
        expect(render()).toContain('>Archive<');
        expect(render(true, [{ ...row, step_code: 'welcome' }])).not.toContain('>Archive<');
        expect(render(true, [{ ...row, completed_at: '2026-01-01T00:00:00Z' }])).toContain('Mark incomplete');
        const archived = render(true, [{ ...row, deleted_at: '2026-01-01' }]);
        expect(archived).toContain('>Restore<');
        expect(archived).not.toContain('Mark complete');
    });
});

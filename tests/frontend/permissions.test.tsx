import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import PermissionsIndex from '@/pages/platform/security/permissions/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: {},
    setLayoutProps: vi.fn(),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

const row = {
    id: 1,
    code: 'custom.example.read',
    description: 'Read an example.',
    sensitivity: 'low' as const,
    translations: [],
};

function render(canManageDefinitions: boolean) {
    return renderToStaticMarkup(
        <PermissionsIndex
            permissions={{
                data: [row],
                current_page: 1,
                last_page: 2,
                from: 1,
                to: 1,
                total: 26,
                per_page: 25,
                prev_page_url: null,
                next_page_url: '?page=2',
            }}
            filters={{
                q: '',
                sensitivity: 'all',
                sort: 'code',
                direction: 'asc',
                locale: '',
                per_page: 25,
            }}
            languageOptions={[]}
            localized={{
                1: { display_name: row.code, description: row.description },
            }}
            sensitivities={[{ value: 'low', label: 'Low' }]}
            canMaintainTranslations={false}
            canManageDefinitions={canManageDefinitions}
            editablePermissionIds={canManageDefinitions ? [1] : []}
            deletablePermissionIds={[]}
        />,
    );
}

describe('permission catalog visibility', () => {
    it('shows catalog data and pagination to a read-only viewer', () => {
        const html = render(false);
        expect(html).toContain(row.code);
        expect(html).toContain('Low');
        expect(html).toContain('?page=2');
        expect(html).not.toContain('Add permission');
    });

    it('offers definition creation to a maintainer', () => {
        expect(render(true)).toContain('Add permission');
    });
});

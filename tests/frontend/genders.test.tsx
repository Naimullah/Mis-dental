import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import Genders from '@/pages/platform/master-data/genders/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: {} }),
}));

const props = {
    genders: {
        data: [{ code: 'unknown', english_name: 'Unknown', is_active: true }],
        prev_page_url: null,
        next_page_url: '/next',
    },
    filters: {
        q: '',
        state: 'all',
        sort: 'code',
        direction: 'asc',
        per_page: 25,
    },
    selected: null,
    base: '/platform/master-data/genders',
};

it('shows catalog actions only to maintainers and retains pagination', () => {
    const viewer = renderToStaticMarkup(
        <Genders {...props} canManage={false} />,
    );
    const manager = renderToStaticMarkup(<Genders {...props} canManage />);
    expect(viewer).toContain('href="/next"');
    expect(viewer).toContain('href="/platform/master-data/genders/unknown"');
    expect(viewer).not.toContain('Add gender');
    expect(viewer).not.toContain('Deactivate');
    expect(manager).toContain('Add gender');
    expect(manager).toContain('Deactivate');
});

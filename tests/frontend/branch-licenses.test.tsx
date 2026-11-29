import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import dari from '../../lang/fa-AF.json';
import pashto from '../../lang/ps-AF.json';
import { translate } from '@/lib/i18n';
import BranchLicensesIndex from '@/pages/platform/tenants/clinics/branches/licenses';

const page = vi.hoisted(() => ({
    props: { direction: 'ltr', translations: {} },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    usePage: () => page,
    Link: ({ href, children }: { href: string; children: ReactNode }) => (
        <a href={href}>{children}</a>
    ),
}));

describe('branch licenses', () => {
    it.each([
        ['ltr', {}, true, false],
        ['rtl', dari, false, true],
        ['rtl', pashto, false, false],
    ] as const)(
        'renders %s with separate edit and verification controls',
        (direction, translations, canManage, canVerify) => {
            page.props = { direction, translations };
            const url = '/platform/tenants/clinics/2/branches/3/licenses';
            const pending = {
                id: 4,
                license_type_id: 1,
                license_type_name: 'Facility',
                license_number: '0005',
                issuing_authority: 'Authority',
                issued_on: '2025-01-01',
                expires_on: null,
                verification_status: 'pending' as const,
            };
            const html = renderToStaticMarkup(
                <BranchLicensesIndex
                    clinic={{ id: 2, name: 'Clinic' }}
                    branch={{ id: 3, name: 'Branch' }}
                    branchLicensesUrl={url}
                    licenses={{
                        data: [
                            pending,
                            {
                                ...pending,
                                id: 5,
                                verification_status: 'verified',
                            },
                        ],
                        current_page: 1,
                        last_page: 2,
                        from: 1,
                        to: 2,
                        total: 3,
                        per_page: 10,
                        prev_page_url: null,
                        next_page_url: url + '?status=pending&page=2',
                    }}
                    types={[{ id: 1, name: 'Facility', is_active: true }]}
                    statuses={[
                        {
                            value: 'pending',
                            label: translate(translations, 'Pending'),
                        },
                        {
                            value: 'verified',
                            label: translate(translations, 'Verified'),
                        },
                    ]}
                    filters={{
                        q: '',
                        type: '',
                        status: '',
                        expiry: '',
                        sort: 'expires_on',
                        dir: 'asc',
                        per_page: 10,
                    }}
                    canManage={canManage}
                    canVerify={canVerify}
                />,
            );
            expect(html).toContain(`dir="${direction}"`);
            expect(html).toContain(
                translate(translations, 'Issuing authority'),
            );
            expect(html).toContain('0005');
            expect(html).toContain(`${url}?status=pending&amp;page=2`);
            expect(
                html.split(`${translate(translations, 'Edit')}</button>`)
                    .length - 1,
            ).toBe(canManage ? 1 : 0);
            expect(
                html.split(`${translate(translations, 'Verify')}</button>`)
                    .length - 1,
            ).toBe(canVerify ? 1 : 0);
        },
    );
});

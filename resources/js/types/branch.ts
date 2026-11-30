import type { ClinicStatus } from '@/types/clinic';

export type BranchStatus = 'draft' | 'active' | 'suspended' | 'closed';

export type BranchRow = {
    id: number;
    code: string;
    name: string;
    localized_name?: string;
    public_description?: string | null;
    legal_entity_id?: number | null;
    legal_entity_name?: string | null;
    country_iso2: string | null;
    time_zone: string | null;
    currency_code: string | null;
    default_locale_code: string | null;
    status: BranchStatus;
    /** Statuses this branch may move to next (server rules). */
    allowed_statuses: BranchStatus[];
    is_main_branch: boolean;
    opened_on: string | null;
    created_at: string | null;
};

export type BranchFilters = {
    q: string;
    status: 'all' | BranchStatus;
    sort: 'code' | 'name' | 'status' | 'created_at';
    dir: 'asc' | 'desc';
    per_page: number;
};

export type BranchClinic = {
    id: number;
    code: string;
    name: string;
    status: ClinicStatus;
};

export type CodeName = { code: string; name: string };

export type BranchLegalEntity = { id: number; legal_name: string };

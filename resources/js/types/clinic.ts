export type ClinicStatus = 'draft' | 'active' | 'suspended' | 'closed';

export type ClinicAction = 'activate' | 'suspend' | 'reactivate' | 'close';

export type ClinicRow = {
    id: number;
    code: string;
    name: string;
    localized_name?: string;
    public_description?: string | null;
    translations?: ClinicTranslation[];
    short_name: string | null;
    facility_type: string;
    ownership_type: string;
    status: ClinicStatus;
    /** Named status changes available now (server rules). */
    allowed_actions: ClinicAction[];
    default_locale_code: string;
    created_at: string | null;
    updated_at: string | null;
};

export type ClinicTranslation = {
    locale_code: string;
    display_name: string;
    public_description: string | null;
};

export type ClinicTranslationLocale = {
    code: string;
    english_name: string;
    native_name: string | null;
    is_active: boolean;
};

export type ClinicFilters = {
    q: string;
    status: 'all' | ClinicStatus;
    facility_type: string;
    ownership_type: string;
    sort: 'code' | 'name' | 'status' | 'created_at';
    dir: 'asc' | 'desc';
    per_page: number;
};

export type Option = { value: string; label: string };

export type LanguageOption = { code: string; name: string };

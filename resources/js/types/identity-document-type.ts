export type DocumentTypeRow = {
    id: number;
    country_code: string;
    code: string;
    name: string;
    optional_format_regex: string | null;
    is_active: boolean;
    /** Patient documents using this type; null when it cannot be read (shown as unknown, never zero). */
    documents_count?: number | null;
};

export type DocumentTypeFilters = {
    country: string;
    status: "all" | "active" | "inactive";
    q: string;
    sort: "code" | "name" | "is_active";
    dir: "asc" | "desc";
    per_page: number;
};

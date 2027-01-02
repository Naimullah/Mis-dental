export type TutorialLanguage = {
    locale_code: string;
    title: string;
    description: string;
};

export type TutorialStepRow = {
    step_code: string;
    sort_order: number;
    /** Role code, or null for everyone. */
    applies_to_role: string | null;
    archived?: boolean;
    protected?: boolean;
    is_active: boolean;
    /** Title in the interface language (or the first available language). */
    title: string;
    languages: TutorialLanguage[];
};

export type TutorialFilters = {
    q: string;
    locale: string;
    audience: string;
    status: "all" | "active" | "inactive" | "archived";
    sort: "sort_order" | "step_code";
    dir: "asc" | "desc";
    per_page: number;
};

export type TutorialLanguageOption = {
    code: string;
    name: string;
    direction: "ltr" | "rtl";
};

export type RoleOption = { code: string; name: string };

export type GuideStep = {
    step_code: string;
    title: string;
    description: string;
    locale_code: string;
    completed_at: string | null;
};

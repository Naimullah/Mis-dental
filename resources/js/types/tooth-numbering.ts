export type ToothNumberingSystemRow = {
    code: string;
    name: string;
    localized_name?: string | null;
    translations?: { locale_code: string; display_name: string }[];
    is_active: boolean;
    /** The default system (FDI) cannot be turned off. */
    is_default: boolean;
    /** Only systems with mapping code can be turned on. */
    has_mapping: boolean;
};

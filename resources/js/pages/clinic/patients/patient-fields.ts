export const statusLabels = {
    active: 'Active',
    inactive: 'Inactive',
    deceased: 'Deceased',
    merged: 'Merged',
} as const;

export const demographicLabels = {
    first_name: 'First name',
    last_name: 'Last name',
    father_name: 'Father name',
    gender_code: 'Gender',
    birth_date: 'Birth date',
    birth_date_precision: 'Birth date precision',
    occupation: 'Occupation',
    blood_group: 'Blood group',
    preferred_locale_code: 'Preferred language',
} as const;

export const precisionLabels = {
    exact: 'Exact date',
    month: 'Month only',
    year: 'Year only',
    unknown: 'Unknown',
} as const;

export type Demographics = Record<
    keyof typeof demographicLabels,
    string | null
>;

export type Patient = Partial<Demographics> & {
    id: number;
    patient_no: string;
    status: keyof typeof statusLabels;
    created_at: string;
};

export type Context = {
    base: string;
    branchName: string;
    canCreate: boolean;
    canUpdate: boolean;
    canViewSensitive: boolean;
};

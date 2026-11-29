import type { Auth } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            locale: string;
            direction: 'ltr' | 'rtl';
            locales: { code: string; name: string }[];
            translations: Record<string, string>;
            can: {
                manageMasterData: boolean;
                viewPermissionCatalog: boolean;
                managePlatformUsers: boolean;
                manageRoles: boolean;
                viewClinics: boolean;
                viewClinicSettings?: boolean;
                viewClinicAddresses?: boolean;
                viewBranchAddresses?: boolean;
                viewBranchContacts?: boolean;
                viewBranchClosures?: boolean;
                viewBranchWorkingHours?: boolean;
                viewBranchLicenses?: boolean;
                viewClinicContacts?: boolean;
                viewClinicLicenses?: boolean;
                viewClinicLegalEntities?: boolean;
                viewLegalEntityTaxRegistrations?: boolean;
                viewTeeth?: boolean;
                viewToothNumbering?: boolean;
                manageClinics: boolean;
                manageTutorials: boolean;
                manageUserRoles: boolean;
                viewAuditLogs: boolean;
                manageRolePermissions: boolean;
            };
            localeManagementUrl: string | null;
            branchAddressesUrl?: string;
            branchContactsUrl?: string;
            branchLicensesUrl?: string;
            branchWorkingHoursUrl?: string;
            branchClosuresUrl?: string;
            [key: string]: unknown;
        };
    }
}

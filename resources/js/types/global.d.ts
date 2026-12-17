import type { Auth } from "@/types/auth";

declare module "react" {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module "@inertiajs/core" {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            locale: string;
            direction: "ltr" | "rtl";
            locales: { code: string; name: string }[];
            translations: Record<string, string>;
            can: {
                manageMasterData: boolean;
                viewPermissionCatalog: boolean;
                managePlatformUsers: boolean;
                manageRoles: boolean;
                viewRoles?: boolean;
                viewClinicSubscriptions?: boolean;
                viewSubscriptionPlans?: boolean;
                viewPositions?: boolean;
                viewServiceCategories?: boolean;
                viewServices?: boolean;
                viewClinicServices?: boolean;
                viewMedicalConditions?: boolean;
                viewGenders?: boolean;
                viewDepartments?: boolean;
                viewClinicUsers?: boolean;
                viewEmployees?: boolean;
                viewEmployeeAssignments?: boolean;
                viewDentists?: boolean;
                viewDentistAssignments?: boolean;
                viewDepartmentTranslations?: boolean;
                viewPositionTranslations?: boolean;
                viewClinics: boolean;
                viewClinicSettings?: boolean;
                viewClinicAddresses?: boolean;
                viewBranchAddresses?: boolean;
                viewBranchContacts?: boolean;
                viewBranchSupportedLocales?: boolean;
                viewClinicUiTranslations?: boolean;
                viewClinicSupportedLocales?: boolean;
                viewBranchSettings?: boolean;
                viewBranchTranslations?: boolean;
                viewBranchMemberships?: boolean;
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
                clinicDashboard?: boolean;
                clinicBranchDashboard?: boolean;
                clinicUsersView?: boolean;
                clinicUsersCreate?: boolean;
                clinicPatientsView?: boolean;
                clinicGendersView?: boolean;
                clinicRoomsView?: boolean;
                dentistSchedulesView?: boolean;
                appointmentsView?: boolean;
                appointmentEventsView?: boolean;
                documentNumberingPoliciesView?: boolean;
                clinicBranchesView?: boolean;
                clinicMembershipsView?: boolean;
                clinicSettingsView?: boolean;
            };
            clinicContext?: {
                consentTemplates?: boolean;
                medicalConditions?: boolean;
                clinic_id: number;
                clinic_code: string;
                clinic_name: string;
                branch_id: number;
                branch_code: string;
            } | null;
            localeManagementUrl: string | null;
            branchAddressesUrl?: string;
            branchContactsUrl?: string;
            branchLicensesUrl?: string;
            branchWorkingHoursUrl?: string;
            branchClosuresUrl?: string;
            branchMembershipsUrl?: string;
            branchSupportedLocalesUrl?: string;
            positionsUrl?: string;
            clinicSubscriptionsUrl?: string;
            clinicUiTranslationsUrl?: string;
            clinicSupportedLocalesUrl?: string;
            branchSettingsUrl?: string;
            branchTranslationsUrl?: string;
            [key: string]: unknown;
        };
    }
}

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
            financialAccountsUrl?: string | null;
            paymentMethodsUrl?: string | null;
            patientPaymentsUrl?: string | null;
            patientNavigation?: {
                links: Record<string, { title: string; url: string }>;
                active: string | null;
            } | null;
            paymentAllocationsUrl?: string | null;
            invoicesUrl?: string | null;
            can: {
                viewAdministrativeAreas: boolean;
                viewIdentityDocumentTypes?: boolean;
                viewPublicHolidays?: boolean;
                viewSpecialties?: boolean;
                viewMeasurementUnits?: boolean;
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
                viewFindingCodes?: boolean;
                viewDiagnosisCodes?: boolean;
                viewToothStatusCodes?: boolean;
                viewGenders?: boolean;
                viewDepartments?: boolean;
                viewClinicUsers?: boolean;
                viewEmployees?: boolean;
                viewEmployeeAssignments?: boolean;
                viewDentists?: boolean;
                viewDentistAssignments?: boolean;
                viewDentistSpecialties?: boolean;
                manageDentistSpecialties?: boolean;
                viewDentistServiceCompetencies?: boolean;
                manageDentistServiceCompetencies?: boolean;
                viewDepartmentTranslations?: boolean;
                viewPositionTranslations?: boolean;
                viewClinics: boolean;
                viewClinicSettings?: boolean;
                viewClinicAddresses?: boolean;
                viewBranchAddresses?: boolean;
                viewBranchAddressesScoped?: boolean;
                viewBranchContacts?: boolean;
                viewBranchSupportedLocales?: boolean;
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
                viewPaymentMethods?: boolean;
                viewCountryLocales?: boolean;
                financialAccountsView?: boolean;
                clinicBranchesView?: boolean;
                clinicMembershipsView?: boolean;
                clinicMembershipsManage?: boolean;
                clinicMembershipRolesManage?: boolean;
                clinicSettingsView?: boolean;
                clinicSettingsManage?: boolean;
            };
            examinationsUrl?: string | null;
            dentalFindingsUrl?: string | null;
            diagnosesUrl?: string | null;
            treatmentPlansUrl?: string | null;
            treatmentSessionsUrl?: string | null;
            clinicContext?: {
                consentTemplates?: boolean;
                medicalConditions?: boolean;
                salaryStructures?: boolean;
                expenseCategories?: boolean;
                inventoryCategories?: boolean;
                inventoryItems?: boolean;
                inventoryItemUnits?: boolean;
                suppliers?: boolean;
                stockLocations?: boolean;
                inventoryReorderPolicies?: boolean;
                accountingPeriods?: boolean;
                documentTemplates?: boolean;
                uiTranslations?: boolean;
                taxRegistrations?: boolean;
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
            clinicSupportedLocalesUrl?: string;
            branchSettingsUrl?: string;
            branchTranslationsUrl?: string;
            [key: string]: unknown;
        };
    }
}

<?php

use App\Enums\PermissionSensitivity;
use App\Models\Permission;

$userIds = static fn (string $value): array => array_values(array_filter(
    array_map('trim', explode(',', $value)),
    static fn (string $id): bool => preg_match('/\A[1-9][0-9]*\z/', $id) === 1,
));

return [
    // Temporary read access until role assignments exist. Use comma-separated user IDs.
    'viewer_ids' => $userIds((string) env('PERMISSION_CATALOG_VIEWER_IDS', '')),
    'translation_maintainer_ids' => $userIds((string) env('PERMISSION_TRANSLATION_MAINTAINER_IDS', '')),
    'definition_maintainer_ids' => $userIds((string) env('PERMISSION_DEFINITION_MAINTAINER_IDS', '')),

    'definitions' => [
        ['code' => Permission::VIEW_GENDERS, 'description' => 'View the gender catalog.', 'sensitivity' => PermissionSensitivity::Low->value],
        ['code' => Permission::MANAGE_GENDERS, 'description' => 'Maintain the gender catalog.', 'sensitivity' => PermissionSensitivity::Medium->value],
        ['code' => Permission::VIEW_BRANCH_GENDERS, 'description' => 'View the gender catalog in an authorized branch.', 'sensitivity' => PermissionSensitivity::Low->value],
        ['code' => Permission::VIEW_CLINIC_DASHBOARD, 'description' => 'View the authorized clinic dashboard.', 'sensitivity' => PermissionSensitivity::Low->value],
        ['code' => Permission::VIEW_CLINIC_BRANCH_DASHBOARD, 'description' => 'View the authorized assigned-branch dashboard.', 'sensitivity' => PermissionSensitivity::Low->value],
        ['code' => Permission::VIEW_CLINIC_USERS_SCOPED, 'description' => 'View users belonging to the authorized clinic or branch.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::CREATE_CLINIC_USERS_SCOPED, 'description' => 'Create users within the authorized clinic.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::UPDATE_CLINIC_USERS_SCOPED, 'description' => 'Edit users within the authorized clinic.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::UPDATE_CLINIC_USER_STATUS_SCOPED, 'description' => 'Activate or deactivate users within the authorized clinic.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::VIEW_CLINIC_BRANCHES_SCOPED, 'description' => 'View branches in the authorized clinic.', 'sensitivity' => PermissionSensitivity::Low->value],
        ['code' => Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED, 'description' => 'View branch memberships in the authorized clinic.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED, 'description' => 'Manage branch memberships in the authorized clinic.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::VIEW_CLINIC_SETTINGS_SCOPED, 'description' => 'View settings of the authorized clinic.', 'sensitivity' => PermissionSensitivity::Medium->value],
        ['code' => Permission::UPDATE_CLINIC_SETTINGS_SCOPED, 'description' => 'Update settings of the authorized clinic.', 'sensitivity' => PermissionSensitivity::Medium->value],
        ['code' => Permission::VIEW_PATIENTS, 'description' => 'View the patient registry of an authorized branch.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::VIEW_SENSITIVE_PATIENT_DATA, 'description' => 'View sensitive patient details in an authorized branch.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::CREATE_PATIENTS, 'description' => 'Register patients in an authorized branch.', 'sensitivity' => PermissionSensitivity::High->value],
        ['code' => Permission::UPDATE_PATIENTS, 'description' => 'Update patient records and lifecycle in an authorized branch.', 'sensitivity' => PermissionSensitivity::High->value],
        [
            'code' => Permission::VIEW_PATIENT_BRANCH_ACCESS,
            'description' => 'View patient branch access grants within authorized scope.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::GRANT_PATIENT_BRANCH_ACCESS,
            'description' => 'Issue and reissue patient branch access grants with approved authority.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::REVOKE_PATIENT_BRANCH_ACCESS,
            'description' => 'Revoke patient branch access grants within authorized scope.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_DEFINITIONS,
            'description' => 'Create, update, and delete custom permission definitions.',
            'sensitivity' => PermissionSensitivity::Critical->value,
        ],
        [
            'code' => Permission::VIEW_ROLES,
            'description' => 'View platform and clinic roles.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::CREATE_ROLES,
            'description' => 'Add custom roles.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::UPDATE_ROLES,
            'description' => 'Rename custom roles.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_ROLES,
            'description' => 'Create and rename custom platform roles; system roles stay read-only.',
            'sensitivity' => PermissionSensitivity::Critical->value,
        ],
        [
            'code' => Permission::MANAGE_USERS,
            'description' => 'Create, edit, activate, and deactivate platform user accounts.',
            'sensitivity' => PermissionSensitivity::Critical->value,
        ],
        [
            'code' => Permission::VIEW_CATALOG,
            'description' => 'View the platform permission catalog.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_MASTER_DATA,
            'description' => 'Access platform master data workflows according to their catalog-specific restrictions.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_TEETH,
            'description' => 'View the FDI tooth catalog.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_TOOTH_TRANSLATIONS,
            'description' => 'Create, update, and remove localized tooth names.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_TOOTH_NUMBERING_TRANSLATIONS,
            'description' => 'Create, update, and remove localized tooth numbering-system names.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_TOOTH_NUMBERING,
            'description' => 'View the tooth numbering systems and whether each is available.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_TOOTH_NUMBERING,
            'description' => 'Rename tooth numbering systems and switch them on or off.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_SUBSCRIPTIONS,
            'description' => 'View clinic subscription terms and coverage.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_SUBSCRIPTIONS,
            'description' => 'Assign plans, transition terms, and manage renewal preferences.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_PLAN_ENTITLEMENTS,
            'description' => 'View global plan entitlements.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_PLAN_ENTITLEMENTS,
            'description' => 'Configure features and limits for draft plans.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_SUBSCRIPTION_PLANS,
            'description' => 'View the global subscription plan catalog.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::EDIT_SUBSCRIPTION_PLANS,
            'description' => 'Create and rename global subscription plans.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS,
            'description' => 'Activate and retire global subscription plans.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_CLINICS,
            'description' => 'View clinics (tenants) and their onboarding status.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_TRANSLATIONS,
            'description' => 'Create, update, and remove localized clinic names and descriptions.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_SETTINGS,
            'description' => 'View organization settings for clinics.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_LEGAL_ENTITIES,
            'description' => 'View clinic legal entity registration records.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS,
            'description' => 'View legal entity tax registration history.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS,
            'description' => 'Create and end legal entity tax registrations.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_LEGAL_ENTITIES,
            'description' => 'Manage clinic legal entity registration records and write tax identifiers.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_ADDRESSES,
            'description' => 'View clinic head office and correspondence addresses.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_CONTACTS,
            'description' => 'View organization-wide clinic contact channels.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_CONTACTS,
            'description' => 'Create, update, and remove clinic contact channels.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_ADDRESSES,
            'description' => 'Create and edit clinic head office and correspondence addresses.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],

        // T02.02 — Branch Addresses
        [
            'code' => Permission::VIEW_BRANCH_ADDRESSES,
            'description' => 'View physical operating, entrance, and delivery addresses of clinic branches.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_CONTACTS,
            'description' => 'View branch contact channels.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_CONTACTS,
            'description' => 'Create, update, and remove branch contact channels.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_ADDRESSES,
            'description' => 'Create and update clinic branch addresses and manage their primary address.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],

        [
            'code' => Permission::VIEW_CLINIC_LICENSES,
            'description' => 'View clinic legal entity licenses.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_WORKING_HOURS,
            'description' => 'View branch weekly working hours.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_WORKING_HOURS,
            'description' => 'Replace the weekly working hours of a branch.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_UI_TRANSLATIONS,
            'description' => 'View clinic interface translation overrides.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::EDIT_CLINIC_UI_TRANSLATIONS,
            'description' => 'Submit clinic interface translation overrides for review.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::REVIEW_CLINIC_UI_TRANSLATIONS,
            'description' => 'Approve or reject clinic interface translation overrides.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_SUPPORTED_LOCALES,
            'description' => 'View branch language overrides.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_SUPPORTED_LOCALES,
            'description' => 'Manage branch language overrides and defaults.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_SUPPORTED_LOCALES,
            'description' => 'View languages configured for clinics.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_SUPPORTED_LOCALES,
            'description' => 'Enable, disable and set default clinic languages.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_SETTINGS,
            'description' => 'View branch settings and inherited values.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_SETTINGS,
            'description' => 'Update branch settings and reset overrides.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_TRANSLATIONS,
            'description' => 'View branch display names and descriptions per language.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_TRANSLATIONS,
            'description' => 'Add, change and remove branch translations.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_MEMBERSHIPS,
            'description' => 'View which clinic users belong to a branch.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_MEMBERSHIPS,
            'description' => 'Grant, change, suspend and revoke branch memberships.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_ROLES,
            'description' => 'View the clinic roles of a branch membership.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_ROLES,
            'description' => 'Assign and remove clinic roles of a branch membership.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_CROSS_BORDER_APPROVALS,
            'description' => 'View cross-border access approvals.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::SUBMIT_CROSS_BORDER_APPROVALS,
            'description' => 'Submit cross-border access requests.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::DECIDE_CROSS_BORDER_APPROVALS,
            'description' => 'Approve, deny and revoke cross-border access requests.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_SUBSCRIPTION_PLAN_PRICES,
            'description' => 'View subscription plan prices.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES,
            'description' => 'Add, correct and end subscription plan prices.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_SUBSCRIPTION_EVENTS,
            'description' => 'View clinic subscription history.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_SUBSCRIPTION_PLAN_TRANSLATIONS,
            'description' => 'View subscription plan translations.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS,
            'description' => 'Add, change and remove subscription plan translations.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_POSITIONS,
            'description' => 'View positions in clinic departments.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_POSITIONS,
            'description' => 'Create, rename and change the status of positions.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_SERVICE_CATEGORIES,
            'description' => 'View service categories.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_SERVICE_CATEGORIES,
            'description' => 'Add, change, deactivate and reactivate service categories.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS,
            'description' => 'Add, change and remove service category translations.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_SERVICES,
            'description' => 'View services.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_SERVICES,
            'description' => 'Add, change, deactivate and reactivate services.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_SERVICE_TRANSLATIONS,
            'description' => 'Add, change and remove service translations.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_SERVICES,
            'description' => 'View clinic services.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_SERVICES,
            'description' => 'Add, change, deactivate and reactivate clinic services.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS,
            'description' => 'Add, change and remove clinic service translations.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_SERVICE_PRICES,
            'description' => 'View clinic service prices.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_SERVICE_PRICES,
            'description' => 'Add, change, end and remove clinic service prices.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_DEPARTMENTS,
            'description' => 'View clinic departments.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_DEPARTMENTS,
            'description' => 'Add, rename, deactivate and reactivate departments.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_ANNOUNCEMENTS,
            'description' => 'View clinic announcements and their translations.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_ANNOUNCEMENTS,
            'description' => 'Write, publish, archive and translate clinic announcements.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_CLINIC_USERS,
            'description' => 'View clinic user accounts.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_USER_ROLES,
            'description' => 'Manage platform user role assignments.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_USERS,
            'description' => 'Create, change, deactivate and reactivate clinic user accounts.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_EMPLOYEES,
            'description' => 'View employees.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_EMPLOYEES,
            'description' => 'Hire, change and terminate employees.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_EMPLOYEE_ASSIGNMENTS,
            'description' => 'View employee branch assignments.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_EMPLOYEE_ASSIGNMENTS,
            'description' => 'Create, change, end and cancel employee branch assignments.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_DENTISTS,
            'description' => 'View dentists.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_DENTISTS,
            'description' => 'Register and change dentists.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_DENTIST_ASSIGNMENTS,
            'description' => 'View dentist branch assignments.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_DENTIST_ASSIGNMENTS,
            'description' => 'Create, change, end and cancel dentist branch assignments.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_DEPARTMENT_TRANSLATIONS,
            'description' => 'View department translations.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_DEPARTMENT_TRANSLATIONS,
            'description' => 'Add, change and remove department translations.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::VIEW_POSITION_TRANSLATIONS,
            'description' => 'View position translations.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::MANAGE_POSITION_TRANSLATIONS,
            'description' => 'Add, change and remove position translations.',
            'sensitivity' => PermissionSensitivity::Low->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_CLOSURES,
            'description' => 'View branch closure periods.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_CLOSURES,
            'description' => 'Schedule and change future branch closures.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VIEW_BRANCH_LICENSES,
            'description' => 'View branch facility licenses.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::MANAGE_BRANCH_LICENSES,
            'description' => 'Create and update pending branch facility licenses.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VERIFY_BRANCH_LICENSES,
            'description' => 'Verify or reject pending branch facility licenses.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_LICENSES,
            'description' => 'Add and edit pending clinic legal entity licenses.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::VERIFY_CLINIC_LICENSES,
            'description' => 'Verify or reject clinic legal entity licenses.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_CLINIC_SETTINGS,
            'description' => 'Change organization settings for clinics.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::CREATE_CLINICS,
            'description' => 'Onboard new clinics (tenants).',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::UPDATE_CLINICS,
            'description' => 'Edit clinic details and change clinic status.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_CLINICS,
            'description' => 'Create clinics, edit their details and change their status.',
            'sensitivity' => PermissionSensitivity::Critical->value,
        ],
        [
            'code' => Permission::MANAGE_TUTORIALS,
            'description' => 'Write and arrange the onboarding tutorial steps in each language.',
            'sensitivity' => PermissionSensitivity::Medium->value,
        ],
        [
            'code' => Permission::VIEW_AUDIT_LOGS,
            'description' => 'View the append-only platform audit log.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
        [
            'code' => Permission::MANAGE_TRANSLATIONS,
            'description' => 'Maintain localized names and descriptions in the permission catalog.',
            'sensitivity' => PermissionSensitivity::High->value,
        ],
    ],
];

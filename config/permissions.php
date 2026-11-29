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
        [
            'code' => Permission::MANAGE_DEFINITIONS,
            'description' => 'Create, update, and delete custom permission definitions.',
            'sensitivity' => PermissionSensitivity::Critical->value,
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

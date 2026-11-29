<?php

namespace App\Models;

use App\Enums\PermissionSensitivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property PermissionSensitivity $sensitivity */
class Permission extends Model
{
    public const VIEW_CATALOG = 'platform.permissions.view';

    public const MANAGE_TRANSLATIONS = 'platform.permissions.translations.manage';

    public const MANAGE_DEFINITIONS = 'platform.permissions.definitions.manage';

    public const MANAGE_MASTER_DATA = 'platform.master_data.manage';

    public const MANAGE_USERS = 'platform.users.manage';

    public const MANAGE_ROLES = 'platform.roles.manage';

    public const MANAGE_USER_ROLES = 'platform.user_roles.manage';

    public const VIEW_AUDIT_LOGS = 'platform.audit_logs.view';

    public const VIEW_CLINICS = 'platform.clinics.view';

    public const MANAGE_CLINIC_TRANSLATIONS = 'platform.clinics.translations.manage';

    public const VIEW_CLINIC_SETTINGS = 'platform.clinic_settings.view';

    public const MANAGE_CLINIC_SETTINGS = 'platform.clinic_settings.manage';

    public const VIEW_CLINIC_LEGAL_ENTITIES = 'platform.clinic_legal_entities.view';

    public const MANAGE_CLINIC_LEGAL_ENTITIES = 'platform.clinic_legal_entities.manage';

    public const VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS = 'platform.legal_entity_tax_registrations.view';

    public const MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS = 'platform.legal_entity_tax_registrations.manage';

    public const VIEW_CLINIC_ADDRESSES = 'platform.clinic_addresses.view';

    public const MANAGE_CLINIC_ADDRESSES = 'platform.clinic_addresses.manage';

    public const VIEW_CLINIC_CONTACTS = 'platform.clinic_contacts.view';

    public const MANAGE_CLINIC_CONTACTS = 'platform.clinic_contacts.manage';

    public const VIEW_CLINIC_LICENSES = 'platform.clinic_licenses.view';

    public const MANAGE_CLINIC_LICENSES = 'platform.clinic_licenses.manage';

    public const VERIFY_CLINIC_LICENSES = 'platform.clinic_licenses.verify';

    public const VIEW_TEETH = 'platform.teeth.view';

    public const MANAGE_TOOTH_TRANSLATIONS = 'platform.teeth.translations.manage';

    public const VIEW_TOOTH_NUMBERING = 'platform.tooth_numbering.view';

    public const MANAGE_TOOTH_NUMBERING = 'platform.tooth_numbering.manage';

    public const MANAGE_TOOTH_NUMBERING_TRANSLATIONS = 'platform.tooth_numbering.translations.manage';

    public const MANAGE_CLINICS = 'platform.clinics.manage';

    public const MANAGE_TUTORIALS = 'platform.tutorials.manage';

    public const VIEW_BRANCH_ADDRESSES = 'platform.branch_addresses.view';

    public const MANAGE_BRANCH_ADDRESSES = 'platform.branch_addresses.manage';

    public const VIEW_BRANCH_CONTACTS = 'platform.branch_contacts.view';

    public const MANAGE_BRANCH_CONTACTS = 'platform.branch_contacts.manage';

    public const VIEW_BRANCH_WORKING_HOURS = 'platform.branch_working_hours.view';

    public const MANAGE_BRANCH_WORKING_HOURS = 'platform.branch_working_hours.manage';

    public const VIEW_BRANCH_CLOSURES = 'platform.branch_closures.view';

    public const MANAGE_BRANCH_CLOSURES = 'platform.branch_closures.manage';

    public const VIEW_BRANCH_LICENSES = 'platform.branch_licenses.view';

    public const MANAGE_BRANCH_LICENSES = 'platform.branch_licenses.manage';

    public const VERIFY_BRANCH_LICENSES = 'platform.branch_licenses.verify';

    public $timestamps = false;

    /** @return HasMany<PermissionTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(PermissionTranslation::class);
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Role::class,
            'role_permissions',
            'permission_id',
            'role_id'
        );
    }

    protected function casts(): array
    {
        return ['sensitivity' => PermissionSensitivity::class];
    }
}

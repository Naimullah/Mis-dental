<?php

namespace App\Models\Permissions;

use App\Enums\PermissionSensitivity;
use App\Models\Roles\Role;
use Database\Factories\Permissions\PermissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property PermissionSensitivity $sensitivity */
class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory;

    use SoftDeletes;

    public const VIEW_CATALOG = 'platform.permissions.view';

    public const MANAGE_TRANSLATIONS = 'platform.permissions.translations.manage';

    public const MANAGE_DEFINITIONS = 'platform.permissions.definitions.manage';

    public const MANAGE_MASTER_DATA = 'platform.master_data.manage';

    public const MANAGE_USERS = 'platform.users.manage';

    public const MANAGE_ROLES = 'platform.roles.manage';

    public const VIEW_ROLES = 'platform.roles.view';

    public const CREATE_ROLES = 'platform.roles.create';

    public const UPDATE_ROLES = 'platform.roles.update';

    public const MANAGE_USER_ROLES = 'platform.user_roles.manage';

    public const VIEW_AUDIT_LOGS = 'platform.audit_logs.view';

    public const VIEW_CLINIC_SUBSCRIPTIONS = 'platform.clinic_subscriptions.view';

    public const MANAGE_CLINIC_SUBSCRIPTIONS = 'platform.clinic_subscriptions.manage';

    public const VIEW_PLAN_ENTITLEMENTS = 'platform.plan_entitlements.view';

    public const MANAGE_PLAN_ENTITLEMENTS = 'platform.plan_entitlements.manage';

    public const VIEW_SUBSCRIPTION_PLANS = 'platform.subscription_plans.view';

    public const EDIT_SUBSCRIPTION_PLANS = 'platform.subscription_plans.edit';

    public const CHANGE_SUBSCRIPTION_PLAN_STATUS = 'platform.subscription_plans.status';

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

    public const CREATE_CLINICS = 'platform.clinics.create';

    public const UPDATE_CLINICS = 'platform.clinics.update';

    public const MANAGE_TUTORIALS = 'platform.tutorials.manage';

    public const VIEW_BRANCH_ADDRESSES = 'platform.branch_addresses.view';

    public const MANAGE_BRANCH_ADDRESSES = 'platform.branch_addresses.manage';

    public const VIEW_BRANCH_CONTACTS = 'platform.branch_contacts.view';

    public const MANAGE_BRANCH_CONTACTS = 'platform.branch_contacts.manage';

    public const VIEW_BRANCH_WORKING_HOURS = 'platform.branch_working_hours.view';

    public const MANAGE_BRANCH_WORKING_HOURS = 'platform.branch_working_hours.manage';

    public const VIEW_CLINIC_UI_TRANSLATIONS = 'platform.clinic_ui_translations.view';

    public const EDIT_CLINIC_UI_TRANSLATIONS = 'platform.clinic_ui_translations.edit';

    public const REVIEW_CLINIC_UI_TRANSLATIONS = 'platform.clinic_ui_translations.review';

    public const VIEW_BRANCH_SUPPORTED_LOCALES = 'platform.branch_supported_locales.view';

    public const MANAGE_BRANCH_SUPPORTED_LOCALES = 'platform.branch_supported_locales.manage';

    public const VIEW_CLINIC_SUPPORTED_LOCALES = 'platform.clinic_supported_locales.view';

    public const MANAGE_CLINIC_SUPPORTED_LOCALES = 'platform.clinic_supported_locales.manage';

    public const VIEW_BRANCH_SETTINGS = 'platform.branch_settings.view';

    public const MANAGE_BRANCH_SETTINGS = 'platform.branch_settings.manage';

    public const VIEW_BRANCH_TRANSLATIONS = 'platform.branch_translations.view';

    public const MANAGE_BRANCH_TRANSLATIONS = 'platform.branch_translations.manage';

    public const VIEW_BRANCH_MEMBERSHIPS = 'platform.user_branch_memberships.view';

    public const MANAGE_BRANCH_MEMBERSHIPS = 'platform.user_branch_memberships.manage';

    public const VIEW_BRANCH_ROLES = 'platform.user_branch_roles.view';

    public const MANAGE_BRANCH_ROLES = 'platform.user_branch_roles.manage';

    public const VIEW_CROSS_BORDER_APPROVALS = 'platform.cross_border_approvals.view';

    public const SUBMIT_CROSS_BORDER_APPROVALS = 'platform.cross_border_approvals.submit';

    public const DECIDE_CROSS_BORDER_APPROVALS = 'platform.cross_border_approvals.decide';

    public const VIEW_SUBSCRIPTION_PLAN_PRICES = 'platform.subscription_plan_prices.view';

    public const MANAGE_SUBSCRIPTION_PLAN_PRICES = 'platform.subscription_plan_prices.manage';

    public const VIEW_SUBSCRIPTION_EVENTS = 'platform.subscription_events.view';

    public const VIEW_SUBSCRIPTION_PLAN_TRANSLATIONS = 'platform.subscription_plan_translations.view';

    public const MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS = 'platform.subscription_plan_translations.manage';

    public const VIEW_POSITIONS = 'platform.positions.view';

    public const MANAGE_POSITIONS = 'platform.positions.manage';

    public const VIEW_SERVICE_CATEGORIES = 'platform.service_categories.view';

    public const VIEW_MEDICAL_CONDITIONS = 'platform.medical_conditions.view';

    public const CREATE_MEDICAL_CONDITIONS = 'platform.medical_conditions.create';

    public const UPDATE_MEDICAL_CONDITIONS = 'platform.medical_conditions.update';

    public const DELETE_MEDICAL_CONDITIONS = 'platform.medical_conditions.delete';

    public const RESTORE_MEDICAL_CONDITIONS = 'platform.medical_conditions.restore';

    public const VIEW_BRANCH_MEDICAL_CONDITIONS = 'clinic.medical_conditions.view';

    public const VIEW_MEDICAL_CONDITION_TRANSLATIONS = 'platform.medical_condition_translations.view';

    public const CREATE_MEDICAL_CONDITION_TRANSLATIONS = 'platform.medical_condition_translations.create';

    public const UPDATE_MEDICAL_CONDITION_TRANSLATIONS = 'platform.medical_condition_translations.update';

    public const VIEW_GENDERS = 'platform.genders.view';

    public const MANAGE_GENDERS = 'platform.genders.manage';

    public const VIEW_BRANCH_GENDERS = 'clinic.genders.view';

    public const VIEW_CLINIC_DASHBOARD = 'clinic.dashboard.view';

    public const VIEW_CLINIC_BRANCH_DASHBOARD = 'clinic.branch.dashboard.view';

    public const VIEW_CLINIC_USERS_SCOPED = 'clinic.users.view';

    public const CREATE_CLINIC_USERS_SCOPED = 'clinic.users.create';

    public const UPDATE_CLINIC_USERS_SCOPED = 'clinic.users.update';

    public const UPDATE_CLINIC_USER_STATUS_SCOPED = 'clinic.users.status';

    public const VIEW_CLINIC_BRANCHES_SCOPED = 'clinic.branches.view';

    public const VIEW_CLINIC_MEMBERSHIPS_SCOPED = 'clinic.memberships.view';

    public const MANAGE_CLINIC_MEMBERSHIPS_SCOPED = 'clinic.memberships.manage';

    public const VIEW_CLINIC_SETTINGS_SCOPED = 'clinic.settings.view';

    public const UPDATE_CLINIC_SETTINGS_SCOPED = 'clinic.settings.update';

    public const VIEW_PATIENTS = 'clinic.patients.view';

    public const VIEW_SENSITIVE_PATIENT_DATA = 'clinic.patients.view_sensitive';

    public const CREATE_PATIENTS = 'clinic.patients.create';

    public const UPDATE_PATIENTS = 'clinic.patients.update';

    public const VIEW_PATIENT_ALLERGIES = 'clinic.patient_allergies.view';

    public const CREATE_PATIENT_ALLERGIES = 'clinic.patient_allergies.create';

    public const UPDATE_PATIENT_ALLERGIES = 'clinic.patient_allergies.update';

    public const VIEW_CONSENT_TEMPLATES = 'clinic.consent_templates.view';

    public const CREATE_CONSENT_TEMPLATES = 'clinic.consent_templates.create';

    public const UPDATE_CONSENT_TEMPLATES = 'clinic.consent_templates.update';

    public const ARCHIVE_CONSENT_TEMPLATES = 'clinic.consent_templates.archive';

    public const RESTORE_CONSENT_TEMPLATES = 'clinic.consent_templates.restore';

    public const VIEW_CONSENT_TEMPLATE_VERSIONS = 'clinic.consent_template_versions.view';

    public const CREATE_CONSENT_TEMPLATE_VERSIONS = 'clinic.consent_template_versions.create';

    public const UPDATE_CONSENT_TEMPLATE_VERSIONS = 'clinic.consent_template_versions.update';

    public const VIEW_PATIENT_CONSENTS = 'portal.patient_consents.view';

    public const CREATE_PATIENT_CONSENTS = 'portal.patient_consents.create';

    public const UPDATE_PATIENT_CONSENTS = 'portal.patient_consents.update';

    public const VOID_PATIENT_CONSENTS = 'portal.patient_consents.void';

    public const VIEW_CLINIC_ROOMS = 'clinic.clinic_rooms.view';

    public const VIEW_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.view';

    public const CREATE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.create';

    public const UPDATE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.update';

    public const ARCHIVE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.archive';

    public const RESTORE_CLINIC_ROOM_TRANSLATIONS = 'clinic.clinic_room_translations.restore';

    public const CREATE_CLINIC_ROOMS = 'clinic.clinic_rooms.create';

    public const UPDATE_CLINIC_ROOMS = 'clinic.clinic_rooms.update';

    public const ARCHIVE_CLINIC_ROOMS = 'clinic.clinic_rooms.archive';

    public const RESTORE_CLINIC_ROOMS = 'clinic.clinic_rooms.restore';

    public const VIEW_DENTIST_SCHEDULES = 'clinic.dentist_schedules.view';

    public const CREATE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.create';

    public const UPDATE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.update';

    public const ARCHIVE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.archive';

    public const RESTORE_DENTIST_SCHEDULES = 'clinic.dentist_schedules.restore';

    public const VIEW_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.view';

    public const CREATE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.create';

    public const UPDATE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.update';

    public const ARCHIVE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.archive';

    public const RESTORE_DOCUMENT_NUMBERING_POLICIES = 'clinic.document_numbering_policies.restore';

    public const VIEW_APPOINTMENTS = 'clinic.appointments.view';

    public const CREATE_APPOINTMENTS = 'clinic.appointments.create';

    public const UPDATE_APPOINTMENTS = 'clinic.appointments.update';

    public const CANCEL_APPOINTMENTS = 'clinic.appointments.cancel';

    public const ARCHIVE_APPOINTMENTS = 'clinic.appointments.archive';

    public const RESTORE_APPOINTMENTS = 'clinic.appointments.restore';

    public const REASON_APPOINTMENTS = 'clinic.appointments.reason';

    public const VIEW_APPOINTMENT_EVENTS = 'clinic.appointment_events.view';

    public const VIEW_PATIENT_MEDICATIONS = 'clinic.patient_medications.view';

    public const CREATE_PATIENT_MEDICATIONS = 'clinic.patient_medications.create';

    public const UPDATE_PATIENT_MEDICATIONS = 'clinic.patient_medications.update';

    public const VIEW_PATIENT_BRANCH_ACCESS = 'clinic.patient_branch_access.view';

    public const GRANT_PATIENT_BRANCH_ACCESS = 'clinic.patient_branch_access.grant';

    public const REVOKE_PATIENT_BRANCH_ACCESS = 'clinic.patient_branch_access.revoke';

    public const VIEW_CLINIC_REPORTS = 'clinic.reports.view';

    public const CREATE_CLINIC_REPORTS = 'clinic.reports.create';

    public const UPDATE_CLINIC_REPORTS = 'clinic.reports.update';

    public const DELETE_CLINIC_REPORTS = 'clinic.reports.delete';

    public const EXPORT_CLINIC_REPORTS = 'clinic.reports.export';

    public const MANAGE_SERVICE_CATEGORIES = 'platform.service_categories.manage';

    public const MANAGE_SERVICE_CATEGORY_TRANSLATIONS = 'platform.service_category_translations.manage';

    public const VIEW_SERVICES = 'platform.services.view';

    public const MANAGE_SERVICES = 'platform.services.manage';

    public const MANAGE_SERVICE_TRANSLATIONS = 'platform.service_translations.manage';

    public const VIEW_CLINIC_SERVICES = 'platform.clinic_services.view';

    public const MANAGE_CLINIC_SERVICES = 'platform.clinic_services.manage';

    public const MANAGE_CLINIC_SERVICE_TRANSLATIONS = 'platform.clinic_service_translations.manage';

    public const VIEW_CLINIC_SERVICE_PRICES = 'platform.clinic_service_prices.view';

    public const MANAGE_CLINIC_SERVICE_PRICES = 'platform.clinic_service_prices.manage';

    public const VIEW_DEPARTMENTS = 'platform.departments.view';

    public const MANAGE_DEPARTMENTS = 'platform.departments.manage';

    public const VIEW_ANNOUNCEMENTS = 'platform.announcements.view';

    public const MANAGE_ANNOUNCEMENTS = 'platform.announcements.manage';

    public const VIEW_CLINIC_USERS = 'platform.clinic_users.view';

    public const MANAGE_CLINIC_USERS = 'platform.clinic_users.manage';

    public const VIEW_EMPLOYEES = 'platform.employees.view';

    public const MANAGE_EMPLOYEES = 'platform.employees.manage';

    public const VIEW_EMPLOYEE_ASSIGNMENTS = 'platform.employee_assignments.view';

    public const MANAGE_EMPLOYEE_ASSIGNMENTS = 'platform.employee_assignments.manage';

    public const VIEW_DENTISTS = 'platform.dentists.view';

    public const MANAGE_DENTISTS = 'platform.dentists.manage';

    public const VIEW_DENTIST_ASSIGNMENTS = 'platform.dentist_assignments.view';

    public const MANAGE_DENTIST_ASSIGNMENTS = 'platform.dentist_assignments.manage';

    public const VIEW_DEPARTMENT_TRANSLATIONS = 'platform.department_translations.view';

    public const MANAGE_DEPARTMENT_TRANSLATIONS = 'platform.department_translations.manage';

    public const VIEW_POSITION_TRANSLATIONS = 'platform.position_translations.view';

    public const MANAGE_POSITION_TRANSLATIONS = 'platform.position_translations.manage';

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

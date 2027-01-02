<?php

/*
| Role → permission matrix (applied by `php artisan role-permissions:sync`).
|
| Edit this file to decide which permissions each role has, then:
|   php artisan role-permissions:sync                 preview (nothing is written)
|   php artisan role-permissions:sync --apply         add the listed grants
|   php artisan role-permissions:sync --apply --prune also remove grants not listed (listed roles only)
|
| - The key is a role code (system roles and local roles that belong to no clinic).
| - Each entry is a permission code, or a wildcard such as 'clinic.patients.*' or '*'.
| - A role that is not listed here is never touched (platform roles are intentionally not listed).
| - Clinic roles cannot receive platform.* permissions. Platform roles may receive clinic.* ones.
| - Every change is written to the audit log. The command refuses to run in production,
|   where grants must go through the owner-approved change-request workflow instead.
|
| Starting point only: review each list before applying it. Clinic roles can only hold clinic.*
| permissions; the clinic.* catalog is: dashboard.view, branch.dashboard.view, branches.view,
| genders.view, memberships.view/manage, patients.view/create/update/view_sensitive,
| patient_branch_access.view/grant/revoke, settings.view/update, users.view/create/update/status.
*/

$dashboards = ['clinic.dashboard.view', 'clinic.branch.dashboard.view', 'clinic.genders.view'];

return [
    // Platform onboarding progress management.
    'platform_admin' => [
        'platform.tutorial_progress.view',
        'platform.tutorial_progress.create',
        'platform.tutorial_progress.update',
        'platform.tutorial_progress.archive',
        'platform.tutorial_progress.restore',
        'platform.subscription_plans.view',
        'platform.subscription_plans.edit',
        'platform.subscription_plans.status',
        'platform.subscription_plan_prices.view',
        'platform.subscription_plan_prices.manage',
        'platform.plan_entitlements.view',
        'platform.plan_entitlements.manage',
        'platform.clinic_subscriptions.view',
        'platform.clinic_subscriptions.manage',
        'platform.subscription_events.view',
        'platform.subscription_plan_translations.view',
        'platform.subscription_plan_translations.manage',
    ],

    // Clinical documents, identity document writes, duplicate reviews, tooth history, prescriptions, items and safety reviews need explicit codes.
    'clinic_admin' => ['clinic.*'],

    // Day-to-day clinic administration without user/membership management or access grants.
    'clinic_sub_admin' => [
        ...$dashboards,
        'clinic.exchange_rates.view',
        'clinic.branches.view', 'clinic.settings.view', 'clinic.users.view', 'clinic.memberships.view',
        'clinic.patients.view', 'clinic.patients.create', 'clinic.patients.update',
        'clinic.patient_branch_access.view',
        'clinic.patient_branch_requests.view',
    ],

    // Front desk: registers and updates patients, sees access grants but cannot issue them.
    'receptionist' => [
        ...$dashboards,
        'clinic.exchange_rates.view',
        'clinic.patients.view', 'clinic.patients.create', 'clinic.patients.update',
        'clinic.patient_branch_access.view',
        'clinic.patient_branch_requests.view',
    ],

    // Clinician: reads patient records including sensitive details.
    'dentist' => [
        ...$dashboards,
        'clinic.exchange_rates.view',
        'clinic.examinations.view', 'clinic.dental_findings.view', 'clinic.diagnoses.view',
        'clinic.treatment_plans.view', 'clinic.treatment_plan_items.view', 'clinic.treatment_plan_item_teeth.view', 'clinic.treatment_sessions.view', 'clinic.session_procedures.view', 'clinic.procedure_teeth.view',
        'clinic.patients.view', 'clinic.patients.view_sensitive', 'clinic.patients.update',
        'clinic.patient_branch_access.view',
        'clinic.patient_branch_requests.view', 'clinic.patient_branch_requests.create', 'clinic.patient_branch_requests.update',
        'clinic.medical_conditions.view',
        'clinic.patient_medical_conditions.view', 'clinic.patient_medical_conditions.create', 'clinic.patient_medical_conditions.update',
        'clinic.patient_allergies.view', 'clinic.patient_allergies.create', 'clinic.patient_allergies.update',
        'clinic.patient_medications.view', 'clinic.patient_medications.create', 'clinic.patient_medications.update',
        'clinic.consent_templates.view', 'clinic.consent_template_versions.view',
    ],

    // Finance can consult live rates when handling payments.
    'finance_cashier' => [...$dashboards, 'clinic.patients.view', 'clinic.exchange_rates.view'],

    // HR and payroll: staff lists only for now (HR permissions are platform-side today).
    'hr_manager' => [...$dashboards, 'clinic.branches.view', 'clinic.users.view', 'clinic.memberships.view'],
    'payroll_officer' => [...$dashboards, 'clinic.users.view'],
];

# Table 052 patient_communication_methods — Step 2 owner approval (12 December 2026)

Owner reply: **"Approve as recommended"**, to the Step 1 findings and the proposal below.

## Findings (Step 1)

- New app: no migration, model, route, service or page for this table.
- Legacy `dentalMIS`: no table of this name. `patient_contacts` (personal/emergency/guardian contacts) is left for table 053.
- Dependencies clinics and patients (049): accepted on SQLite.

## Approved schema and rules

Columns: the 8 on the sheet (`id`, `clinic_id`, `patient_id`, `method_type`, `value`, `normalized_value`, `is_primary`, `verified_at`) plus `created_at`, `updated_at`, `deleted_at`.

1. `method_type` in `phone`, `email`, `whatsapp` (CHECK).
2. Emails trimmed and lowercased; phone numbers keep digits and a leading `+`.
3. No duplicate live value per patient and type; different patients may share one.
4. At most one live primary per patient and type.
5. No verify action yet; `verified_at` stays empty.
6. Soft delete; restore only when no live row conflicts.
7. Read-only for `deceased` and `merged` patients.
8. Reuse existing patient permissions (no new ones): viewing needs the sensitive-patient-data permission, changes need patient update; authorised branches only.
9. Values never go to logs or audit details; audit records type and changed field names.
10. List and form inside the patient page, with search and pagination. No exports.

Restrictive FKs to `clinics` and `patients (clinic_id, id)`; index `(clinic_id, patient_id)`. SQLite-only migration; PostgreSQL deferred, not waived.

## Not covered

Applying the migration or any seed to the development database, PostgreSQL, deployment, table 053.

# 111 dentist_service_competencies | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 111.

## Step 1 findings

- **New app:** nothing exists for this association.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Dependencies:** `clinics`, `dentists` and `clinic_services` (`database/migrations/services/`) exist, are migrated on the development database and have `UNIQUE (clinic_id, id)`. Clinic services are deactivated, never deleted.
- **Parent screen:** the clinic's dentist edit form, which since table 110 already has a specialties section.

## Step 2 proposal

**Schema (one additive migration)**
1. The sheet's four columns, primary key (`dentist_id`, `clinic_service_id`), composite foreign keys (`clinic_id`, `dentist_id`) and (`clinic_id`, `clinic_service_id`), so the dentist and the service belong to the same clinic.
2. No extra column: `is_active` is the logical removal. Triggers block physical delete and any change to the three keys.

**Behavior** (the same rules as table 110)
3. Tick and untick the services a dentist can perform. Only an active clinic service can be newly ticked; one deactivated later stays listed until unticked. Unticking sets `is_active` off; ticking again is a new authorized action on the same row.
4. A closed clinic cannot be changed. A terminated employee's dentist record can lose competencies but not gain them.
5. Every change is audited with the dentist and service ids.
6. This records competence only. Appointments and treatments will not be blocked or filtered by it; no other table uses it yet.

**Access and screen**
7. New permissions `platform.dentist_service_competencies.view` / `.manage`, the same flat platform-wide gate as the other dentist screens.
8. A second section in the dentist edit form: checkboxes of the clinic's services with a search box, saved with its own button; a count of competencies in the dentist list. English, Dari and Pashto; right to left; loading, empty and access-denied states.

**Other**
9. Model, factory and tests, including the sheet's three cases. Seed data: N/A. Listing, pagination and exports: N/A (no page of its own).
10. The migration and permission sync are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.

## Step 2 approval and implementation review | 23 December 2026

The owner replied **"approve"** after the four proposed column definitions were restated. Treating this as approval of `clinic_id BIGINT NOT NULL`, `dentist_id BIGINT NOT NULL`, `clinic_service_id BIGINT NOT NULL`, and `is_active BOOLEAN NOT NULL`, with the composite primary key and clinic-scoped foreign keys described above. The owner also asked to complete the work. The reply does not supply missing prerequisite sign-off records for `clinic_services` or `dentists`; do not mark those dependencies signed off.

At review time, the implementation files were already present in the working tree. I retained them and corrected clinic scoping in competency reads and updates: every competency query now uses the clinic id, and the all-clinics dentist listing returns no competency ids. Create and update are separate permissions; adding or reauthorizing a competency needs create, while deactivation needs update. The form's saving label was corrected and the parent form now shows a translated denied-access message. No demo competency seed data is added: it would create real authorization assignments without an owner-selected dentist/service pairing.

**Implementation present:** additive migration with a composite PK, both tenant composite FKs, supporting indexes, SQLite/PostgreSQL key immutability and no-delete guards; read-only composite-key model and factory; validated request; transactional service with audit records on every add/remove; permission-gated update route; competency checkboxes embedded in the dentist form, with service search, validation messages and access-denied state. Listing, pagination and exports are N/A because the association is edited in the parent dentist form.

**Checks:** `DentistCompetencyTest` passed (8 tests, 109 assertions) on in-memory SQLite, including migration/schema, valid audited create, another-clinic link/read isolation, separate create/update permissions, database constraints and audit rollback. `tests/frontend/dentists.test.tsx` passed (9 tests). Pint passed for the changed PHP files; translation JSON parsed successfully. Dari and Pashto strings exist; the form applies the active locale's direction. No real-browser RTL check was run.

**Open evidence/blockers:** no final sign-off record found for `clinic_services` or `dentists`; no role is granted the new permissions; no real development-database migration or permission sync was run. The page remains under platform tenant administration and uses `platform.dentist_service_competencies.*` permissions, so clinic-account administrator access still needs an explicit scope decision before it can be claimed. No owner close for table 111 is recorded.


## Verification after interruption | 23 December 2026

The owner told this session **"complete it"**. Table 111's files had not changed since 11:32. This session did not change its code.

- `DentistCompetencyTest`, `DentistSpecialtyTest` and `DentistTest`: 20 pass. Dentists page test: 9 pass. Pint and PHPStan clean on the table's files.
- Vitest 527 of 528 (table 094's known case); `tsc` clean; build passes.
- Full PHP suite 1809 tests: 1712 passed, 87 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures, and 1 failure in `SpecialtyTest` listing, in specialty files being changed for table 113 by other work.
- On a copy of the development database the 111 migration ran cleanly (table, 2 triggers). The real database is unchanged. A permission sync there would add the 4 competency permissions and also 3 `clinic.doctor_compensation_contracts` permissions from other work in progress.


## Acceptance and development database migration | 23 December 2026

The owner replied **"Accept and migrate"**: the table 111 build and its evidence are accepted, and the migration and permission sync approved for the real development database. N/A: listing to pagination and exports (edited inside the dentist form).

- Backup first: `database/backups/database-before-111-competencies-20261223-125214.sqlite` (integrity ok).
- Only the 111 migration was run; 17 others remain pending.
- `permissions:sync --apply`: permissions 342 to 349 (4 competency permissions and 3 `clinic.doctor_compensation_contracts` permissions from other work, as told to the owner). Role grants stayed at 649 during the sync; user roles 5.
- Checked: table and 2 triggers present, no rows, integrity ok. Not opened in a browser.

Close (24) is left for the owner's word. The earlier open point stands: no written sign-off record was found for `clinic_services` or `dentists`.

The owner replied **"Close 111"**: table 111 `dentist_service_competencies` is closed, with these open points carried forward: no written sign-off record for `clinic_services` or `dentists`; no browser check; Dari and Pashto strings need native review; no role has the new permissions. Next table on the sheet: 112 `branch_service_prices`.

# 110 dentist_specialties | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 110.

## Step 1 findings

- **New app:** nothing exists for this association: no table, model, route, screen, permission or test.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Dependencies:** `clinics` and `dentists` (`database/migrations/staff/`, has `UNIQUE (clinic_id, id)`) are in use; `DentistTest` passes 5 of 5. `specialties` is table 109, built and closed today.
- **Parent screen:** the dentists page per clinic (`platform/tenants/clinics/dentists`), with an add and edit form.

## Step 2 proposal

**Schema (one additive migration)**
1. The three columns, primary key (`dentist_id`, `specialty_id`), composite foreign key (`clinic_id`, `dentist_id`) to the dentist, foreign key to `specialties`.
2. **One extra column, `deleted_at`**, so removing a specialty is a logical removal as the lifecycle line asks. Adding it again is a new authorized action that brings the same row back.
3. Triggers block physical delete and any change to the three key columns.

**Behavior**
4. Add and remove a dentist's specialties. Only an active specialty can be added; one that was deactivated stays listed until removed.
5. A closed clinic cannot be changed. A terminated employee's dentist record can lose specialties but not gain them. Professional status does not restrict this.
6. Every add and removal is audited with the dentist and specialty ids.

**Access and screen**
7. New permissions `platform.dentist_specialties.view` / `.manage`, the same flat platform-wide gate as the other dentist screens. "Another clinic" is covered by clinic-scoped URLs and keys.
8. Screen: a specialties section of checkboxes in the dentist edit form, saved with its own button, and the specialty names shown in the dentist list. A newly registered dentist gets specialties by editing. English, Dari and Pashto; right to left; loading, empty and access-denied states. Specialty names stay English until table 113.

**Other**
9. Model, factory and tests, including the sheet's three cases. Seed data: N/A (no real assignments to seed). Exports: N/A.
10. The migration and permission sync are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 23 December 2026

The owner replied **"Approve as recommended"**: all ten points approved, including the extra `deleted_at` column.

**Built:** migration `database/migrations/staff/2026_12_23_130000_create_dentist_specialties_table.php` (PostgreSQL branch written, never run); `DentistSpecialty` model and factory; `DentistSpecialties` service; request; controller; `routes/dentist-specialties.php` (one PUT that saves the dentist's full list); permissions `platform.dentist_specialties.view` / `.manage`; a specialties section in the dentist edit form (`components/dentists/specialties-form.tsx`) and a list column; two new Dari and Pashto strings (machine drafted). Shared files touched: `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `bootstrap/app.php`, `DentistController.php`, the dentists page and its test.

**To know:** the specialties section appears when editing a dentist, so changing specialties needs the dentist manage permission as well as the specialty one. A request without the permission gets a plain 403. Each save has no separate loading state for the list beyond the button's "Saving…".

**Checks:** `DentistSpecialtyTest` and `DentistTest` 12 pass; dentists page test 6 pass; Pint and PHPStan clean on the new files; Vitest 523 of 524 (table 094's known case); build passes. Full PHP suite 1801 tests: 1705 passed, 87 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures.

**Development database:** unchanged. On a copy, the migration and permission sync (2 new, no updates) ran cleanly.

**Not done:** no browser check; native translation review.

Proposed for acceptance: 01–10, 16–20, 22, 23. N/A: 11–15 (no list of its own; specialties sit inside the dentist page), 21 (no export).


## Acceptance and development database migration | 23 December 2026

The owner replied **"Accept and migrate"**: checkpoints 01–10, 16–20, 22 and 23 accepted on the evidence above (11–15 and 21 N/A), and the migration and permission sync approved for the real development database.

- Backup first: `database/backups/database-before-110-dentist-specialties-20261223-102642.sqlite` (integrity ok).
- Only the 110 migration was run; 21 other migrations remain pending.
- `permissions:sync --apply`: permissions 340 to 342; role grants (509) and user roles (5) unchanged.
- Checked: table and 2 triggers present, no rows, integrity ok. Not opened in a browser.

24 (close) is left for the owner's word.

The owner replied **"Close 110"**: checkpoint 24 accepted. Table 110 `dentist_specialties` is closed.

Carried forward: no browser check; Dari and Pashto strings need native review; no role has the new permissions. Next table on the sheet: 111 `dentist_service_competencies`.

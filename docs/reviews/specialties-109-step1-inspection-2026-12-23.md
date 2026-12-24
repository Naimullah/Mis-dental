# 109 specialties | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 109.

## Step 1 findings

- **New app:** nothing exists: no migration, model, service, route, page, permission or test, and nothing refers to specialties.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`; the only mention is a navigation note saying Dental Specialties has no page. There is no data to carry over.
- **Data dictionary** (row T06.01): the four columns below, all "Proposed". The tracker shows 109 as not started.
- **Dependents:** `dentist_specialties` (110) and `specialty_translations` (113). Neither exists yet. Nothing is needed before this table.

## Step 2 proposal

**Schema (one additive migration)**
1. The four columns: `id`, `code` VARCHAR(40), `name` VARCHAR(180), `is_active`.
2. `code` unique ignoring case, uppercase letters, digits and underscore, 2 to 40 characters, never changed after creation.
3. **No `deleted_at`.** Deactivate and activate stand in for delete and restore, as for the other global catalogs. Triggers block delete and code change.

**Behavior and access**
4. Create, edit name, activate and deactivate. A new specialty starts active. Every change is audited; a refused write too.
5. This is one global catalog, so it is edited by platform administrators, not by clinic admins as the sheet's "Tenant / Clinic Admin" suggests. Permissions `platform.specialties.view` / `.create` / `.update`; default deny; the open-access switch does not apply. Clinics will read active specialties when tables 110 onward use them.
6. Page under Master Data: list, search by code or name, status filter, sort, pagination, form; English, Dari and Pashto; right to left; loading, empty and access-denied states.

**Data and other**
7. Model, factory and an idempotent, audited seeder (local and testing only) with: General dentistry, Restorative dentistry, Orthodontics, Endodontics, Periodontics, Prosthodontics, Pediatric dentistry, Oral surgery, Oral medicine, Oral pathology, Oral radiology, Dental public health. English names only; translations are table 113.
8. Tests, including the sheet's two cases. Exports: N/A (the sheet asks for none).
9. The migration, seeder and permission sync are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 23 December 2026

The owner replied **"Approve as recommended"**: all nine points approved (no soft delete; platform administrators only).

**Built:** migration `database/migrations/reference-data/2026_12_23_120000_create_specialties_table.php` (four columns, unique uppercase code, checks, no-delete and fixed-code triggers; PostgreSQL branch written, never run); `Specialty` model, factory, `SpecialtySeeder` (12 entries, audited, local and testing only); `SpecialtyPolicy`, request, validation rules, `SpecialtyService`, controller, `routes/specialties.php`; permissions `platform.specialties.view` / `.create` / `.update`; page with sidebar link; Dari and Pashto strings (machine drafted). Shared files touched: `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `bootstrap/app.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx` and its test, the two language files.

**Checks:** `SpecialtyTest` 8 pass, page test and sidebar test pass; Pint and PHPStan clean on the table's files; Vitest 521 of 522 (table 094's known case); build passes. Full PHP suite 1794 tests: 1698 passed, 87 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures.

**Development database:** unchanged. On a copy, migration, seeder (12 rows) and permission sync (3 new, no updates) ran cleanly.

**Not done:** no browser check; native translation review.

Proposed for acceptance: 01–20, 22, 23. N/A: 21 (no export).


## Acceptance and development database migration | 23 December 2026

The owner replied **"Accept and migrate"**: checkpoints 01–20, 22 and 23 accepted on the evidence above (21 N/A), and the migration, seeder and permission sync approved for the real development database.

- Backup first: `database/backups/database-before-109-specialties-20261223-101344.sqlite` (integrity ok).
- Only the 109 migration and `SpecialtySeeder` were run; 21 other migrations remain pending.
- `permissions:sync --apply`: permissions 337 to 340; role grants (509) and user roles (5) unchanged.
- Checked: 12 active specialties, 12 audit records, 2 triggers, integrity ok. Not opened in a browser.

24 (close) is left for the owner's word.

The owner replied **"Close 109"**: checkpoint 24 accepted. Table 109 `specialties` is closed.

Carried forward: no browser check; Dari and Pashto strings need native review; no role has the new permissions. Next table on the sheet: 110 `dentist_specialties`.

# 106 employee_documents | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 106.

## Step 1 findings

- **New app:** nothing exists: no migration, model, service, route, page, permission or test.
- **Legacy:** no matching table found in `D:\dental\dentalMIS` (database, app, docs and `reference_only` searched), so there is no data to carry over.
- **Data dictionary** (`claude-base-document`, row T05.04) lists the sheet's eight columns, all "Proposed", with the rule "Private HR file; no public file_path". The tracker shows 106 as not started.
- **Dependencies:** `clinics`, `employees` (`database/migrations/staff/`, has `UNIQUE (clinic_id, id)`, never deleted) and `users` exist and are in use. This session knows of no separate written sign-off record for them.
- **No upload pattern yet:** no code in the app accepts an uploaded file. Private files are written by the app to the `local` disk (`storage/app/private`). The PHP on this machine limits uploads to 2 MB.

## Step 2 proposal

**Schema (one additive migration)**
1. The eight columns as listed, plus `deleted_at` for the lifecycle.
2. Composite foreign key (`clinic_id`, `employee_id`) to `employees`; indexes on (`clinic_id`, `employee_id`) and `uploaded_by`; unique `storage_key`.
3. `document_type` limited to: `identity`, `contract`, `qualification`, `professional_license`, `other`.
4. `mime_type` limited to: `application/pdf`, `image/jpeg`, `image/png`.
5. Triggers: no delete; `clinic_id`, `employee_id`, `storage_key`, `mime_type`, `uploaded_by` and `created_at` never change.

**Behavior**
6. Upload: PDF, JPG or PNG up to 2 MB, type checked from the file's content. Stored privately under a random name; the original file name is not kept (no column for it). The storage key is never sent to the browser, logged or exported.
7. Update changes `document_type` only. A new file means a new upload and archiving the old one.
8. Archive (soft delete) and restore; the file is kept. Restore rechecks permission and the clinic.
9. A terminated employee can still receive documents. A closed clinic cannot be changed.
10. Audit: upload, type change, archive, restore **and each download**, with ids only.

**Access and screen**
11. Permissions `platform.employee_documents.view` / `.manage`, the same flat platform-wide gate as tables 100 to 104. **Please note:** these are personal HR files, so anyone given the permission sees them for every clinic. A clinic-limited model for tenant admins would be extra work; say if you want it.
12. Page per employee (from the employee list): list, search by type, pagination, upload, download, change type, archive, restore; English, Dari and Pashto.

**Other**
13. Factory and tests. Seed data: N/A (it would need real files). Exports: N/A.
14. The migration and permission sync are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 23 December 2026

The owner replied **"Approve as recommended"**: all 14 points approved, including the flat platform-wide gate for these HR files.

**Built:**
- Migration `database/migrations/staff/2026_12_23_100000_create_employee_documents_table.php` (eight columns plus `deleted_at`, composite key to the employee's clinic, checks, no-delete and fixed-file triggers; PostgreSQL branch written, never run).
- `EmployeeDocumentType`, `EmployeeDocument` model (storage key hidden), factory, `EmployeeDocuments` service, request, controller, `routes/employee-documents.php` (six routes), permissions `platform.employee_documents.view` / `.manage` (High), gates.
- Page `employees/documents.tsx`, a Documents link on the employee list, Dari and Pashto strings (machine drafted, need native review).
- Shared files touched: `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `bootstrap/app.php`, `EmployeeController.php`, the employee list page, `Employee.php` (doc tags), the two language files.

**Behavior to know:** an archived document cannot be downloaded until restored; the download name is the type and id; a closed clinic is read-only.

**Checks:** `EmployeeDocumentTest` 8 tests and the page test 5 tests pass; with `EmployeeTest` and `RolePermissionConcurrencyTest`, 16 pass. Pint and PHPStan clean on the files above. Build passes. Vitest 507 of 508 tests; the failing test is table 094's case, and `clinic-ui-layout-105-temp.test.tsx` (not from this session) fails to load. Full PHP suite 1773 tests: 1676 passed, 87 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures, and 2 `RolePermissionConcurrencyTest` failures that pass on rerun. A doc-tag and migration wording change for PHPStan came after the full run; the focused tests were rerun.

**Development database:** migration and permission sync ran cleanly on a copy (table and 2 triggers, no foreign key violations). The real database is unchanged, so the Documents link and page are not usable there until you approve the migration and permission sync.

**Not done:** no browser check with a real upload; PostgreSQL never run; native translation review.

Proposed for acceptance: 01–20, 22, 23. N/A: 21 (no export).


## Acceptance, development database migration and close | 23 December 2026

The owner replied **"Accept and migrate"**: checkpoints 01–20, 22 and 23 accepted on the evidence above, 21 N/A, and the migration and permission sync approved for the real development database.

- Backup first: `database/backups/database-before-106-employee-documents-20261223-091256.sqlite` (integrity ok).
- Only the 106 migration was run (`--path`); 21 other migrations remain pending.
- `permissions:sync --apply`: permissions 237 to 330 (the two new ones and others that were missing), details of the two `platform.legal_entity_tax_registrations` permissions updated; role grants (509) and user roles (5) unchanged.
- Checked: table and 2 triggers present, integrity check ok. The page was not opened in a browser. Only the platform owner can use it until the new permissions are granted to a role.

24 (close) is left for the owner's word.

The owner replied **"Close 106"**: checkpoint 24 accepted. Table 106 `employee_documents` is closed.

Carried forward: no browser check with a real upload; PostgreSQL migration never run; Dari and Pashto strings need native review; the new permissions are not granted to any role. Next table on the sheet: 107 `employee_salary_structures`.

# 118 document_templates | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 118.

## Step 1 findings

- **The table already exists as a small stub** (`2026_11_29_130000_create_branch_settings_table.php`, extended by `..._140000_harden_...`): `id`, `clinic_id`, `name`, `code` (unique per clinic), `is_active`, `created_at`, `updated_at`. `branch_settings.print_template_id` points to it with a clinic-composite key.
- **Writers today:** the platform branch settings screen (creates a template from code and name) and `DemoClinicContentSeeder`. Audit: `document_template.created`. No page of its own, policy, model or versioning. Nothing renders or prints from it.
- **Development data:** 4 rows (Patient receipt and Prescription for clinics 1 and 2), none selected by any branch.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Dependencies:** `clinics`, `clinic_branches`, `locales` are in use. No separate written sign-off record is known to this session. `branch_settings` (119) depends on this table.

## Step 2 proposal

**Schema (one additive migration; `name`, `code` and timestamps stay)**
1. Add `branch_id` (empty = whole clinic), `document_type`, `locale_code`, `title`, `paper_size`, `header_text`, `footer_text`, `show_logo`, `version_no` (starts at 1).
2. **Optional column `numbering_system_code`: add it**, meaning the digits used when printing: empty (language default), `latn` (123), `arab` or `arabext` (Arabic and Persian digits). Stored numbers never change.
3. `document_type`: invoice, receipt, credit_note, refund, payment, quotation, prescription. `paper_size`: A4, A5, LETTER, THERMAL_80, THERMAL_58.
4. Existing rows: type from the code (Patient receipt to receipt, Prescription to prescription; any other to receipt), language from the clinic, title from the name, A4, no logo, version 1. SQLite cannot add foreign keys to an existing table, so branch and language rules are enforced by triggers. Triggers also block delete and moving a template to another clinic or branch.

**Behavior**
5. Create, edit, activate and deactivate; no delete. Each change to printed content raises `version_no`; earlier text is not kept (only audit records that it changed). Issued documents do not exist yet; when they do, they must copy the text they were printed with. Say if you want past versions stored now.
6. A language must be enabled for the clinic. A closed or inactive clinic or branch cannot be changed.
7. The platform branch settings screen and the demo seeder keep working: they will fill the new fields with defaults.

**Access and screen**
8. **Clinic portal**, like table 115: `/clinic/{clinic}/document-templates`, permissions `clinic.document_templates.view` / `.create` / `.update` for the clinic administrator. Clinic-wide templates are open to any administrator of the clinic; a branch template needs an active membership in that branch.
9. List, search, filters (type, language, branch, status), sorting, pagination and form; English, Dari and Pashto; right to left; loading, empty and access-denied states. No print preview or PDF.

**Other**
10. Model, factory, tests for the sheet's four cases; the existing demo seeder supplies sample rows. Exports: N/A.
11. The migration and permission sync, and any role grant, are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 23 December 2026

The owner replied **"Approve as recommended"**: all eleven points approved (past versions are not stored).

**Built:** additive migration `database/migrations/clinics/2026_12_23_190000_extend_document_templates.php` (PostgreSQL branch written, never run); `TemplateDocumentType`, `DocumentTemplate` model and factory; policy, request, `DocumentTemplates` service, clinic controller, `routes/document-templates.php`; permissions `clinic.document_templates.view` / `.create` / `.update`; page `clinic/document-templates`, sidebar link; Dari and Pashto strings (machine drafted). Shared files touched: `Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, the two language files.

**One difference from point 7:** the platform branch settings screen and the demo seeder were not changed. The database completes their rows (type from the code, the clinic's language, the name as title, A4).

**Checks:** `DocumentTemplateTest` 9 pass; page test 5 pass; `BranchSettingsTest` passes except its known old-path case; Pint and PHPStan clean on the table's files; Vitest 537 of 538 (table 094's known case); build passes. Full PHP suite 1828 tests: 1732 passed, 87 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures (type and style fixes came after; the focused tests were rerun).

**Development database:** unchanged. On a copy, the migration completed the 4 existing templates correctly (integrity and foreign keys ok) and the sync adds only the 3 new permissions. No role would hold them.

**Not done:** no browser check; native translation review.

Proposed for acceptance: 01–20, 22, 23. N/A: 21 (no export).


## Acceptance, development database migration and role grant | 23 December 2026

The owner replied **"Accept, migrate, grant"**: checkpoints 01–20, 22 and 23 accepted on the evidence above (21 N/A); the migration, permission sync and a grant to the clinic administrator role approved for the real development database.

- Backup first: `database/backups/database-before-118-document-templates-20261223-135827.sqlite` (integrity ok).
- Only the 118 migration was run; 18 migrations remain pending.
- `permissions:sync --apply`: permissions 358 to 361. The three were then granted to the system `clinic_admin` role (audited, bypassing the role change-request workflow); role grants 655 to 658.
- Checked: the 4 existing templates carried over, 7 triggers, integrity and foreign keys ok; one administrator in each active clinic can view the page. Not opened in a browser.

24 (close) is left for the owner's word.

The owner replied **"Close 118"**: checkpoint 24 accepted. Table 118 `document_templates` is closed.

Carried forward: no browser check; Dari and Pashto strings need native review; PostgreSQL migration never run; nothing prints from the templates yet. Next table on the sheet: 119 `branch_settings`.

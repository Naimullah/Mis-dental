# 104 branch_supported_locales | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 104.

## Step 1 findings

**Legacy table:** no `branch_supported_locales` or similar was found in `D:\dental\dentalMIS` (database, app and docs searched).

**Dependencies:** `clinics` and `locales` are in use (`clinic_supported_locales`, table 103, closed today); `clinic_branches` is a core table. This session knows of no separate written sign-off record for them.

**Already built:**
- Migration `database/migrations/clinics/2026_11_29_160000_create_branch_supported_locales_table.php`: the sheet's five columns; primary key (`clinic_id`, `branch_id`, `locale_code`); composite foreign keys to the branch and to the clinic's own language list; a default must be enabled; one default per branch; triggers following `clinic_branches.default_locale_code`; backfill; a PostgreSQL version (never run).
- Model `BranchSupportedLocale` (pivot), service `BranchSupportedLocales` (transaction, row locks, closed clinic or branch refused, default cannot be disabled; audits `branch.locale_enabled`, `_disabled`, `_inherited`, `_default_changed`, `_default_inherited`), controller, request, routes with `platform.branch_supported_locales.view` / `.manage`, and the page shared with table 103 (translations complete).
- Rows are overrides: a branch with no row follows the clinic.

**Checks now:** `BranchSupportedLocaleTest` 3 of 3 pass; the shared page's Vitest file 3 of 3; Pint clean; PHPStan 1 typing finding (`rules()`).

## Differences from the sheet and gaps

1. **Screen:** the sheet says fields inside the parent forms; a separate page per branch is built (same as 103).
2. **Access:** flat platform-wide permission, not Tenant / Clinic Admin limited to allowed branches. Any holder can manage every branch.
3. **Removal and restore:** "disable" keeps a row; "inherit" deletes the override row (audited). Both are explicit authorized actions. Because a branch follows its clinic, a language the clinic disables and later enables returns to inheriting branches without a new branch action.
4. **Database:** nothing stops a direct delete, a key change, or a default row that disagrees with the branch's `default_locale_code`. The application does none of these.
5. **Tests:** no assertion on the `_enabled` or `_disabled` audit records; cross-clinic branch access is tested for reading only; no acceptance test; no factory.

## Step 2 proposal

1. Typing-only fix on the request. No behavior change.
2. Add `BranchSupportedLocaleAcceptanceTest`: disable and enable are saved and audited by the signed actor; another clinic's branch cannot be linked, read or changed; a user without the permission is denied.
3. Keep the separate page and the flat platform gate, as you approved for 103 and 100. "A user without that branch" then means a user without the permission.
4. Keep the inheritance behavior as built. No new database guards, factory or schema change.
5. Delete/restore: disable, enable and inherit stand in for it. Exports: N/A.

Waiting for your written approval before changing any file.


## Step 2 approval and work | 23 December 2026

The owner replied **"Approve as recommended"**: all five points approved.

**Done (no behavior or schema change):** a doc shape on `UpdateBranchSupportedLocaleRequest::rules()`; new `BranchSupportedLocaleAcceptanceTest` (disable and enable saved and audited with the signed actor; another clinic's branch not linked, read or changed; a user without the permission denied).

**Checks:** supported-locale tests (clinic and branch) 14 pass, 170 assertions. Pint and PHPStan clean on the two changed files. Vitest 497 of 498 (table 094's known case); `tsc` reported nothing. Build not rerun (no frontend change). Full PHP suite 1759 tests: 1664 passed, 87 old-path errors, 4 known `AdministratorBaselineTest` failures and the known `UserRoleTest` failure.

**Not done:** no browser check; the PostgreSQL migration has never been run.

Proposed for acceptance: 01–18, 20, 22, 23. N/A: 19 (disable, enable and inherit stand in), 21 (no export).


## Close | 23 December 2026

The owner replied **"Accept and close 104"**: checkpoints 01–18, 20, 22 and 23 accepted; 19 and 21 N/A; 24 accepted with this entry. Table 104 `branch_supported_locales` is closed.

Carried forward: no browser check; PostgreSQL migration never run; no database guard against direct delete or key change (not requested). Next table on the sheet: 105 `clinic_ui_translation_overrides`.

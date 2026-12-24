# 103 clinic_supported_locales | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 103.

## Step 1 findings

**Legacy table:** no `clinic_supported_locales` or similar was found in `D:\dental\dentalMIS` (database, app and docs searched). Its locale tables are global and country level only.

**Dependencies:** `clinics` and `locales` are in use and tested. This session knows of no separate written sign-off record for them.

**Already built:**
- Migration `database/migrations/clinics/2026_11_29_150000_create_clinic_supported_locales_table.php`: the sheet's five columns; primary key (`clinic_id`, `locale_code`); foreign keys; a default must be enabled; one default per clinic; triggers that keep the membership in step with `clinics.default_locale_code`; backfill from clinic and branch defaults; a PostgreSQL version (never run).
- Model `ClinicSupportedLocale` (pivot), service `ClinicSupportedLocales` (transaction, row locks, closed clinic refused, inactive language refused, a clinic or branch default cannot be disabled; audits `clinic.locale_enabled`, `clinic.locale_disabled`, `clinic.locale_default_changed`).
- List query, controller, request, routes with `platform.clinic_supported_locales.view` / `.manage`; React page; 29 translation keys present in Dari and Pashto.
- Removal is logical (disable); there is no delete route; enabling again is a new authorized action.

**Checks now:** `ClinicSupportedLocaleTest` 4 of 5 pass; Vitest page test 3 of 3; Pint clean; PHPStan 22 typing findings.

## Differences from the sheet and gaps

1. **The backfill test fails.** `test_migration_backfills_clinic_and_branch_defaults` requires the two migrations at their old path; they now sit in `database/migrations/clinics/`. It is one of the known old-path errors, so the backfill is currently unverified.
2. **Screen:** the sheet says fields inside the clinic form; what is built is a separate page per clinic.
3. **Access:** the sheet says Tenant / Clinic Admin; access is the flat platform-wide permission. Any holder can manage every clinic, so a clinic admin cannot self-serve. Rows are scoped to the clinic in the URL, but there is no "another clinic's user" to deny.
4. **Database:** nothing stops a direct delete of a membership, including the default, or a change of its key. The application never does either.
5. **Audit:** no test asserts the `clinic.locale_enabled` record.
6. No model factory and no dedicated acceptance test.

## Step 2 proposal

1. Fix the two migration paths in the test (test only) and confirm the backfill passes.
2. Typing-only PHPStan fixes on this table's files. No behavior change.
3. Add `ClinicSupportedLocaleAcceptanceTest`: enabling succeeds and is audited by the signed actor; acting on one clinic leaves another's rows unchanged; a user without the permission cannot read or change.
4. Keep the separate page (N/A to "inside the parent form") and the flat platform gate, as you chose for table 100.
5. No new database guards, no factory (rows are created by triggers and the service), no schema change. Say if you want delete and key guards: that needs an additive migration.
6. Delete/restore: disable and enable stand in for it. Exports: N/A.

Waiting for your written approval before changing any file.

## Step 2 approval and work | 23 December 2026

The owner replied **"Approve as recommended"**: all six points approved.

**Done (no behavior or schema change):**
- `ClinicSupportedLocaleTest`: the two migration paths corrected; the backfill test now passes, so the backfill is verified.
- Typing: doc shapes on the form request and the list query; each query-builder row is read through an array so its columns are known. PHPStan and Pint clean on the table's files.
- New `ClinicSupportedLocaleAcceptanceTest`: enabling is saved and audited with the signed actor; another clinic's list and rows are unaffected; a user without the permission can neither read nor change.

**Checks:** supported-locale tests (clinic and branch) 11 pass, 143 assertions. Vitest 497 of 498 (table 094's known case). `tsc` clean, build passes. Full PHP suite 1756 tests: 1661 passed, 87 old-path errors (one fewer, fixed here), 4 known `AdministratorBaselineTest` failures and the known `UserRoleTest` failure.

**Not done:** no browser check; the PostgreSQL migration has never been run.

Proposed for acceptance: 01–18, 20, 22, 23. N/A: 19 (disable and enable stand in; no delete), 21 (no export). Screen is a separate page and access is the flat platform gate, as approved.


## Close | 23 December 2026

The owner replied **"Accept and close 103"**: checkpoints 01–18, 20, 22 and 23 accepted; 19 and 21 N/A; 24 accepted with this entry. Table 103 `clinic_supported_locales` is closed.

Carried forward: no browser check; PostgreSQL migration never run; no database guard against direct delete or key change (not requested). Next table on the sheet: 104 `branch_supported_locales`.

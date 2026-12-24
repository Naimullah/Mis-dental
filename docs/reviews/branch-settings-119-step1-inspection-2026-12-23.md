# 119 branch_settings | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 119.

## Step 1 findings

- **Already built:** migration `database/migrations/clinics/2026_11_29_130000_...` (the sheet's eleven columns; one row per branch; composite clinic keys to branch and template; range and boolean checks; identity trigger; PostgreSQL branch never run), model, `BranchSettingsService` (show inherited values, save overrides, create a template; audits `branch.settings_updated` / `_reset`), request, platform screen `/platform/tenants/clinics/{clinic}/branches/{branch}/settings`, permissions `platform.branch_settings.view` / `.manage`. Appointments and invoices already read these settings.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Dependencies:** `clinics`, `clinic_branches` in use; `document_templates` is table 118, closed today.
- **Data:** 2 rows on the development database.
- **Checks now:** `BranchSettingsTest` 4 of 5 pass (the fifth requires a migration at its old path); Pint clean; PHPStan 14 typing findings; all 12 page labels in Dari and Pashto.

## Differences from the sheet and gaps

1. **A new gap since table 118:** templates can now belong to one branch, but settings still accept **any** active template of the clinic. A branch can select, and is offered, another branch's template.
2. The sheet marks the override columns "required"; as built they are empty when the branch inherits, which the sheet's own step 4 asks for.
3. **Access:** flat platform-wide permission, not Tenant / Clinic Admin limited to allowed branches.
4. **Screen:** one form per branch; no list, search or pagination (there is one row per branch). No note for view-only users.
5. Audit records do not say which settings changed. No factory, no acceptance test. The migration replay test uses the old path.

## Step 2 proposal

1. **Fix gap 1:** a branch may select only a clinic-wide template or its own branch's. Enforced in the service and the offered list, plus an additive database trigger. An existing selection is left as it is.
2. Keep the empty-means-inherit columns. No change to the table itself.
3. Keep the platform screen and flat gate, as you chose for the other existing branch tables. "A user without that branch" then means a user without the permission. Say if you want a clinic portal page instead: that is new work.
4. Audit the names of the settings that changed, with before and after values (none are sensitive).
5. View-only note on the screen; typing-only PHPStan fixes; correct the old migration path in the test; a factory; an acceptance test for the sheet's four cases.
6. Listing to pagination (11–15), delete/restore and exports: N/A (one form per branch; clearing a field returns it to inherited).
7. The new migration is not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 23 December 2026

The owner replied **"Approve as recommended"**.

**Built:** a branch can newly select only a clinic-wide print template or its own (service, offered list, and triggers in `database/migrations/clinics/2026_12_23_200000_restrict_branch_print_templates.php`; PostgreSQL branch written, never run). Audit records now carry the changed settings with before and after values. View-only note on the screen (Dari and Pashto machine drafted), `BranchSettingFactory`, typing fixes (including doc annotations in `Clinic`, `ClinicBranch`, `ClinicSetting`), three acceptance tests, and the old migration path corrected.

**Checks:** `BranchSettingsTest` and `DocumentTemplateTest` 17 of 17 pass; `branch-settings.test.tsx` 2 pass; Pint and PHPStan clean on the service, controller, request and models; build passes. On a copy of the development database the migration applies (2 rows kept, integrity and foreign keys ok). The development database is unchanged.

**Full suites are not clean, for a reason outside this table:** `lang/fa-AF.json` and `lang/ps-AF.json` were overwritten at 14:20 by another process and now lack text added since the last commit (the 118 strings included). Vitest 503 of 538; full PHP suite 1738 of 1836 (86 old-path errors, 5 known failures, 3 missing-translation failures). `tsc` also reports errors in `clinic/accounting-periods`, which is not this table. Acceptance should wait for the language files.

## Language files restored | 23 December 2026

The owner replied **"Nothing running, restore"**. `lang/fa-AF.json` and `lang/ps-AF.json` were rebuilt by adding only missing entries: the git object snapshot of 06:47 today, then exact Dari/Pashto pairs from local session logs for later work (1737 to 2325 entries each; no current entry changed). What overwrote the files is unknown.

**Checks after restoring:** Vitest 537 of 538 (table 094's known case); full PHP suite 1741 of 1836 (86 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures).

No translation was found for a few texts on other work: accounting periods, chart of accounts, doctor compensation contracts, branch service price overlap, specialty translations saved, and the "Memberships and roles" link.

Table 119 proposed for acceptance: 01–10, 16–18, 20, 22, 23. N/A: 11–15 (one form per branch), 19 (clearing a field returns it to inherited), 21 (no export). Not done: browser check, native translation review.

## Acceptance and development database | 23 December 2026

The owner replied **"Accept and migrate"**: checkpoints 01-10, 16-18, 20, 22 and 23 accepted; N/A 11-15, 19 and 21 as above. Backup `database/backups/database-before-119-branch-settings-20261223-143827.sqlite` (integrity ok), then only the 119 migration was run: 2 settings rows kept, 5 triggers, integrity and foreign keys ok; 18 other migrations remain pending. 24 (close) is left for the owner's word.

The owner replied **"Close 119"**: checkpoint 24 accepted. Table 119 `branch_settings` is closed.

Carried forward: no browser check; Dari and Pashto strings need native review; PostgreSQL migration never run. Next table on the sheet: 120 `expense_category_translations`.

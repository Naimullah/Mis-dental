# 085 invoice_item_teeth | Implementation and acceptance review | 21 December 2026

Sheet: R1.7, S09 Patient billing, receipts & refunds, size S (working day 140), **protected** lifecycle. Needs: invoice_items, teeth. Used later by: no table. Next table: 086 patient_payments.

Status: Closed on 22 December 2026.

## Original inspection before implementation

**New app.** No table, migration, model, route, service, screen, permission, translation or test for `invoice_item_teeth` (searched app, database, config, routes, resources/js, tests and docs, and the development database). No existing field holds teeth of an invoice line.

**Legacy app (`D:\dental\dentalMIS`).** Nothing about teeth in app, database, resources/js, routes or config, and no invoice line table. Nothing to carry over.

**What it needs**

| Table | State on record |
| --- | --- |
| invoice_items (084) | Closed today |
| teeth | Built as a read-only catalog (52 FDI teeth, identity fixed, no deletes); its **final owner sign-off was never recorded** (noted at the close of 080) |

**Already there to reuse:** `procedure_teeth` (080) holds the teeth of a session procedure, frozen once performed; the procedure screen has a teeth chooser labelled with the clinic's own numbering system; `invoice_items` has `UNIQUE (clinic_id, id)` for this table.

**Gaps in the sheet**

1. No created-by or time.
2. It asks for view, create and update, but a link has nothing to edit: "update" can only mean removing a tooth.
3. It says "teeth on manual invoice lines" but not what happens on billed procedure lines.
4. No delete rule, although removing a draft line must deal with its teeth.

## Design approved at Step 2

**Columns:** `clinic_id`, `invoice_item_id`, `tooth_id`, plus `created_by`, `created_at`. Primary key `(invoice_item_id, tooth_id)`; tenant key `(clinic_id, invoice_item_id)` to `invoice_items`; `tooth_id` to `teeth`. No status, no amounts.

**Decisions**

1. **Manual lines only.** The database refuses teeth on a billed procedure line. Such a line shows the procedure's teeth, read only, so nothing is stored twice.
2. **Teeth change only while the invoice is a draft**; a link is never edited (remove and add). This is the draft deletion that needs your approval.
3. **Removing a draft line removes its teeth first**, audited, in the same transaction. This changes the closed 084 service.
4. **Teeth are optional**, any permanent or primary tooth, no repeats. They do not change quantity or price.
5. **Permissions** (branch scoped, default deny, no role): `clinic.invoice_item_teeth.view`, `create` (add a tooth), `update` (remove a tooth). Invoice and line view are needed too, and setting teeth in the line form also needs the line's create or update permission. Removing a whole line needs only the line's update permission.
6. **Audit** `invoice_item_tooth.added|removed` with line and tooth ids only.
7. **Screen:** a teeth chooser in the manual line form and a teeth entry in the line list, with the clinic's numbering; English, Dari, Pashto, right to left. The lines list already gives search and paging; no separate list or export.
8. **Proceed although `teeth` has no recorded sign-off.**
9. **SQLite only**, as for 084. A demo tooth on the demo draft lines. `ClinicRoomAccessTest` will need to drop this table before `invoice_items`.

## Step 2 approval recorded on 21 December 2026

The owner replied **"Approve as recommended"**: the columns and all 9 decisions are approved, including the change to the closed 084 line service and building on `teeth` without a recorded sign-off. 01 and 02 are accepted. Step 3 has not started.

## Step 3 evidence | 21 December 2026

**Built:**
- `database/migrations/finance/2026_12_21_140000_create_invoice_item_teeth_table.php`: primary key `(invoice_item_id, tooth_id)`, tenant key to `invoice_items`, restrict on every parent; add and remove only on a draft invoice; manual lines only; no edits. SQLite only.
- `InvoiceItemTooth` model and factory, `InvoiceItem::teeth()`.
- `DemoInvoiceItemToothSeeder` (tooth 16 on each demo draft line, audited), registered in `DemoDataSeeder`.
- `tests/Feature/InvoiceItemToothSchemaTest.php` (4 tests).
- `ClinicRoomAccessTest` now drops `invoice_item_teeth` before `invoice_items`.

**Until Step 4:** removing a line that has teeth is refused by the database, and the 084 service does not yet remove them first, so such a removal fails with a server error.

**Runs:**
- Invoice line, line teeth and clinic room tests: 35 pass. PHPStan and Pint clean on this step's files.
- Full PHP suite: 1608 tests, 1508 passed, 30903 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrate, permission sync and demo seed clean; 2 lines, 2 line teeth; foreign key check empty; real database unchanged.

Proposed for acceptance: 03 Migration, 04 Model, 05 DB integrity.

## Step 3 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 3"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above. Step 4 has not started.

## Step 4 evidence | 21 December 2026

**Built:**
- `InvoiceItemToothPolicy`, `InvoiceItemToothService` (replace the set, remove with a line, tooth codes in the clinic's numbering).
- Permissions `clinic.invoice_item_teeth.view|create|update`, branch scoped, held by no role.
- `tooth_ids` accepted when adding or editing a line; `GET` and `PUT .../items/{item}/teeth` for one line.
- Line lists carry `tooth_codes` only for users who may view line teeth.
- Audit `invoice_item_tooth.added|removed` with line and tooth ids only.
- **Closed 084 changed (decision 3):** the line service now removes a line's teeth first, so the Step 3 server error is fixed.

**Choice to note:** on a billed procedure line, the procedure's teeth are shown to anyone with the line teeth view permission; the separate procedure teeth permission is not also required.

**Runs:**
- Invoice line, line teeth and clinic room tests: 39 pass, including 4 new teeth tests (set and remove with audit; bad input, billed line, issued invoice; permissions and other clinic; audit rollback).
- Full PHP suite: 1612 tests, 1512 passed, 30990 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures (run before a one-line type fix in the test file, which was re-run).
- Copy of the development database: migrate, permission sync and demo seed clean; 2 lines, 2 line teeth; foreign key check empty; real database unchanged.
- PHPStan and Pint clean on this step's files. New server messages get Dari and Pashto in Step 5.

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 15 Pagination (the line list carries the teeth, with its search and paging).
13 Sorting and 14 Filtering: proposed N/A, a line's teeth are a small set shown in tooth order.

## Step 4 acceptance recorded on 21 December 2026

The owner replied **"Confirm N/A and accept"**: 06 to 12 and 15 are accepted on the evidence above. 13 Sorting and 14 Filtering are N/A: a line's teeth are a small set shown in tooth order. Step 5 has not started.

## Reinspection and Steps 5 and 6 | 21 December 2026

The current source already has the approved five-column link, service, permissions, routes, demo data and React integration. Only `invoice_item_teeth` associates a manual line with a tooth. A billed line reads its procedure's teeth. The local development SQLite file inspected read-only does not contain the invoice tables yet. No migration or seeding was run against it.

The legacy source and local SQLite schemas in `D:\dental\dentalMIS` (database.sqlite, p03_dev.sqlite and four backups) contained no invoice line tooth link or equivalent field. There are no legacy fields to list. No remote database was inspected. The 084 close record confirms owner acceptance. Final sign-off for the teeth catalog remains undocumented, as allowed in the recorded Step 2 decision.

**Screen review.** The draft manual line form and the paged invoice line list in `resources/js/components/invoice-lines.tsx` already included the chooser, search by description, permissions and read-only tooth codes. This pass added localized tooth names to the chooser using active catalog translations with the original name as fallback, improved checkbox labels, surfaced individual tooth validation errors and hid an unusable chooser when only removal is permitted. Corrected the Pashto group labels and selection error. No schema or permission change.

**Verification**

- In-memory SQLite passed 50 tests with 1,021 assertions across InvoiceItemToothSchemaTest, InvoiceItemAccessTest, InvoiceItemSchemaTest, InvoiceAccessTest and ClinicRoomAccessTest. Coverage includes audited draft adds and replacements, draft removal, rollback on audit failure, cross-clinic denial, billed lines, issued and void protection, demo seeding and translated names with fallback.
- The invoice and invoice-line frontend suites passed 18 tests. These include search, paging, denied and empty states, loading, validation, tooth selection and permission limits.
- Headless Chrome rendered the invoice page with synthetic data and a simulated Inertia submission in English, Dari and Pashto at widths of 390 and 1280 pixels. All six layouts had the expected direction, 52 choices, no page overflow and no off-screen tooth labels. Replacing a tooth submitted only the new ID in all three locales. Backend persistence was verified separately by HTTP tests.
- TypeScript, Pint and PHPStan on the relevant code passed. Reviewed the affected source and tests directly because several files are untracked. Tracked changes passed `git diff --check`. The full project suite was not rerun in this pass.

**Owner review pending.** Verify a draft manual line with permanent and primary teeth, replace a tooth, check the audit and unchanged price, then confirm that the teeth remain visible and locked after issue. Checkpoint 19 covers approved draft unlinking only. Restore does not apply because there is no soft deletion. Proposed N/A for 21 because the approved workflow has no separate export. No new acceptance or closure has been recorded.

**Full-suite runs added by the table 085 session (after the above):**
- Full Vitest: 85 files, 412 tests pass; `tsc --noEmit` clean; build passes.
- Full PHP suite: 1628 tests, 1526 passed, 31327 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures. It includes table 086 work in progress in the same folder; two earlier runs failed only because that work was half written.
- Copy of the development database: migrate, permission sync and demo seed clean; 2 lines, 2 line teeth; foreign key check empty; real database unchanged.

Proposed for Step 5 acceptance: 16 React UI, 17 Create, 18 Update, 19 Delete/restore (draft unlinking only), 20 Localization, and 21 Exports as N/A (decision 7).

## Step 5 acceptance recorded on 21 December 2026

The owner replied **"Confirm N/A and accept"**: 16 to 20 are accepted on the evidence above (19 is draft unlinking only; there is no restore). 21 Exports is N/A: the approved workflow has no export. 22 to 24 remain open.

## Step 6 evidence | 22 December 2026 (run by the table 085 session)

**Sheet case and the tests that cover it** (S = `InvoiceItemToothSchemaTest`, A = `InvoiceItemAccessTest`):

| Case | Test | Result |
| --- | --- | --- |
| Valid create and update succeeds and is audited | A `teeth_are_set_with_the_line_or_alone_audited_by_id_and_removed_with_the_line` (set with the line, replace, set alone, audit ids only, removed with the line) | pass |
| Another clinic's line, tooth or link rejected | A `teeth_need_their_own_permissions_and_stay_inside_the_clinic`, S `only_a_manual_line_takes_each_tooth_once_within_its_clinic` | pass |
| Bad input, billed procedure line, issued invoice refused | A `teeth_bad_input_billed_lines_and_issued_invoices_are_refused`, S `links_are_never_edited_block_line_removal_and_freeze_after_draft` | pass |
| Audit failure leaves nothing behind | A `a_tooth_audit_failure_rolls_back_the_line`, S `the_demo_seeder_adds_one_audited_tooth_and_rolls_back_on_audit_failure` | pass |
| Tooth names in the chooser, with fallback | A `invoice_tooth_chooser_localizes_names_and_falls_back_when_a_translation_is_removed` | pass |

**Runs (22 December, folder quiet for three minutes first):**
- Invoice line, line teeth, invoice and clinic room PHP tests: 50 pass, 1021 assertions.
- Invoice Vitest: 18 pass. The full Vitest, `tsc` and build were run in Step 5 (412 tests); no frontend change since.
- Full PHP suite: 1628 tests, 1526 passed, 31372 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrate, permission sync and demo seed clean; 2 lines, 2 line teeth; foreign key check empty; real database unchanged.

**Not covered:** PostgreSQL (SQLite only, decision 9); no concurrency probe (a line's teeth change only inside the line's draft transaction, which the 084 probe covered).

Proposed for acceptance: 22 Automated tests, 23 Acceptance tests.

## Step 6 acceptance recorded on 22 December 2026

The owner replied **"Accept Step 6"**: 22 Automated tests and 23 Acceptance tests are accepted on the SQLite evidence above. Step 7 (close) has not started.

## Step 7 close-out check | 22 December 2026

**State:** 01 to 12, 15 to 20, 22 and 23 accepted; 13, 14 and 21 N/A with reasons (a line's teeth are a small set shown in tooth order; no export in the approved workflow); 24 Close waits for the owner.

**Re-checked now:** this table's files are present (15 files); Pint and PHPStan clean on the PHP ones; invoice, line teeth and clinic room tests 50 pass (1021 assertions); invoice Vitest 18 pass; the real development database has no `invoice_item_teeth` table. The last full PHP suite (Step 6, 1628 tests) had only the 96 old-path errors and 4 `AdministratorBaselineTest` failures; the full Vitest, `tsc` and build were run in Step 5.

**Changes outside this table:** the 084 line service now takes a line's teeth off before removing the line, and 084's controller, request and list carry the teeth; the invoice page sends the tooth catalog and abilities; `ClinicRoomAccessTest` drops `invoice_item_teeth` before `invoice_items`. Another session refined the chooser in `invoice-lines.tsx` after Step 5 (tooth names in other languages, single-tooth errors, remove-only users); it is covered by the tests above.

**Stays open after closing:**
- The real development database lacks the migrations, the permission sync and the demo teeth (needs a backup and the owner's word).
- No role holds `clinic.invoice_item_teeth.view|create|update`.
- Dari and Pashto strings are machine drafted and need native review.
- The screen has been rendered only in a headless browser by another session, not checked by a person.
- SQLite only; PostgreSQL is not supported by these finance tables.
- The `teeth` catalog still has no recorded owner sign-off.
- A later migration that rebuilds `invoice_items` or `invoices` must drop and recreate this table's triggers.
- `TreatmentPlanItemDemoSeederTest` can fail by chance (it searches audit rows for `1500`).
- Nothing is committed.

Next table in order: 086 `patient_payments`; another session is already building it in this folder, so it should not be opened here without the owner's word.

## Closed on 22 December 2026

The owner replied **"Approve and close"**: 24 Close is accepted and table 085 `invoice_item_teeth` is closed. The items listed as open in the Step 7 check stay open. Table 086 was not opened by this session.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting (N/A) | [x] 14 Filtering (N/A) | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

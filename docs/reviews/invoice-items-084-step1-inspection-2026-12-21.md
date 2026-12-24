# 084 invoice_items | Step 1 inspection and Step 2 proposal | 21 December 2026

Sheet: R1.7, S09 Patient billing, receipts & refunds, size M (working days 138-139), **protected** lifecycle. Needs: clinics, invoices, session_procedures, tax_codes. Used later by: invoice_item_teeth.

Status: Closed on 21 December 2026.

## Findings

**New app.** No migration, model, route, service, page, permission, translation or test for `invoice_items` (searched app, database, routes, config, resources/js, tests and lang). The sheet says "reported partly done": **nothing exists**, so there is nothing to keep or rebuild.

**Legacy app (`D:\dental\dentalMIS`).** No invoice or invoice line table (only permission codes and their translations). Nothing to carry over. Some storage folders there could not be read (permission denied); they hold old test databases.

**What it needs**

| Table | State on record |
| --- | --- |
| clinics | No written close record |
| invoices (083) | Closed today (PostgreSQL test waived) |
| session_procedures (079) | Closed 20 December |
| tax_codes (P01.10) | **Not accepted**: the module review shows "Awaiting approval" (country dependency, PostgreSQL, UI evidence). The table, model and service exist, with 2 Afghanistan rows in the dev database |

**Problems in the sheet**

1. `description_snapshot` is listed as NUMERIC(19,4) and as money. A description is text; this looks like a mistake.
2. It lists no created-by or timestamps.
3. It asks for view, create and update only, so a wrong line on a draft could never be removed.
4. It does not say how tax, discount and line totals are calculated.

## Proposed design (needs your approval)

**Columns:** the 11 on the sheet, with `description_snapshot` as **text, 1 to 255 characters**, plus `created_by`, `created_at`, `updated_at`. Composite tenant keys to invoice and procedure; `UNIQUE (clinic_id, id)` for table 085.

**Decisions**

1. **Lines change only while the invoice is a draft.** The database refuses any insert, change or removal afterwards.
2. **Removing a line from a draft is allowed** (real removal, audited). This is the draft deletion the sheet says needs explicit approval.
3. **Two kinds of line.** A procedure line, or a manual line with a typed description, quantity and price.
4. **Billable procedure:** same patient and branch as the invoice, same currency, status performed or signed. Description, price (the actual fee) and quantity 1 are copied from it and cannot be typed.
5. **No double billing:** a procedure can be on only one line of any invoice that is not void. Voiding the invoice frees it.
6. **A billed procedure cannot be marked "entered in error"** until its line is removed or its invoice voided. This adds a database rule on table 079, which is closed.
7. **Tax** is chosen from the codes of the legal entity's country, in effect today in the branch's time zone, and is added on top of the price. Tax is computed, never typed.
8. **Amounts:** line total = quantity × price − discount + tax. Gross and tax are rounded half up per line to the currency's decimals. Quantity is above 0, nothing is negative, and discount cannot exceed quantity × price. All in one currency, with no conversion.
9. **Invoice totals** (083) are recalculated from the lines in the same transaction. Issue is refused if there are no lines, the totals do not match them, or a line's tax version no longer applies on the issue date. This changes the closed 083 service and its tests.
10. **Permissions** (branch scoped, default deny, no role): `clinic.invoice_items.view`, `create`, `update` (update covers removal). The invoice view permission is also needed.
11. **Audit** `invoice_item.created|updated|removed` with ids and changed field names; no amounts or description text.
12. **Screen:** a lines section inside the invoice detail on the Invoices page, with add, edit, remove, search and paging; English, Dari, Pashto, right to left. No export or print.
13. **Proceed although `tax_codes` is not accepted**, using it as it stands; its open items stay with P01.10.
14. SQLite only, as for 083. Demo lines on the demo draft invoices; finance migration folder and seeder.

## Step 2 approval recorded on 21 December 2026

The owner replied **"Approve as recommended"**: the columns and all 14 decisions are approved, including the changes to tables 079 and 083 and building on the not yet accepted `tax_codes`. 01 and 02 are accepted. Step 3 has not started.

## Step 3 evidence | 21 December 2026

**Built** (additive):
- `database/migrations/finance/2026_12_21_130000_create_invoice_items_table.php`: `invoice_items` with tenant keys to invoice and procedure and `UNIQUE (clinic_id, id)`; text, quantity and money checks; currency decimals and line arithmetic; insert, change and removal only on a draft invoice; fixed identity and billed-procedure values; billable-procedure and no-double-billing rules; and on `session_procedures`, no "entered in error" while billed (decision 6). SQLite only.
- `app/Models/Finance/InvoiceItem.php`, `Invoice::items()`, `database/factories/Finance/InvoiceItemFactory.php`.
- `database/seeders/Finance/DemoInvoiceItemSeeder.php` (one 1 x 100 AFN line per demo draft invoice, totals to match, audited), registered in `DemoDataSeeder`.
- `tests/Feature/InvoiceItemSchemaTest.php`.

**Limits of the database rules:** the line total is checked within half a unit of the currency, not the exact rounding; the tax amount and tax code's country and period are not checked. All are left to the Step 4 service.

**One existing test changed:** `ClinicRoomAccessTest` drops `session_procedures` to stand in for later tables, so it now drops `invoice_items` first. A later migration that rebuilds `session_procedures`, `treatment_sessions`, `invoices` or `currencies` must drop and recreate these triggers.

**Runs:**
- `InvoiceItemSchemaTest`: 6 tests, 93 assertions, pass. With the invoice and session procedure tests: 44 tests, pass.
- Full PHP suite: 1592 tests, 1492 passed, 30577 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures. An earlier run also failed `TreatmentPlanItemDemoSeederTest` once; it passed alone and in the last run. It searches audit rows for strings such as `1500`, which random ids can contain.
- Copy of the development database: migrated through 084, permission sync and demo seed clean; 2 draft invoices with 2 lines totalling 200; foreign key check empty; copy deleted; real database unchanged.
- Pint and PHPStan clean on this table's files.

Proposed for acceptance: 03 Migration, 04 Model, 05 DB integrity.

## Step 3 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 3"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above. Step 4 has not started.

## Step 4 evidence | 21 December 2026

**Built:**
- `InvoiceItemService` (add, edit, remove, billable procedures, tax code list) with `InvoiceCalculator` (exact decimals, half up per line), `InvoiceItemPolicy`, `InvoiceItemRequest`, `InvoiceItemController`, `routes/invoice-items.php` (list, add, edit, remove; search, sort, paging).
- Permissions `clinic.invoice_items.view|create|update`, branch scoped, held by no role; invoice view is needed too.
- Audit `invoice_item.created|updated|removed`: ids and changed field names, no amounts or description.

**Changes to closed work (decisions 6 and 9):**
- 083 `InvoiceService::issue` refuses an invoice with no lines, totals that differ from the lines, or a tax code that no longer applies on the issue date. `InvoiceAccessTest` now adds a line in the test that issues.
- 079 `SessionProcedureService` gives a plain message when a billed procedure is marked entered in error (the database already refused it).

**Choices to note:**
- Tax is charged on quantity x price minus discount.
- An edit that leaves out the discount or tax code keeps the current value; an explicit empty value clears it. Editing a taxed line recomputes the tax with today's rate of that code version and refuses if it no longer applies.
- A billed procedure line takes discount and tax only.
- The new server messages have no Dari or Pashto yet (Step 5).

**Runs:**
- Invoice tests (083 and 084): 31 pass, including 6 new access tests (calculation, lines and issue, billing once, invalid input, other clinic and permissions, audit rollback).
- Full PHP suite: 1599 tests, 1498 passed, 30715 assertions; the 96 old-path errors, 4 `AdministratorBaselineTest` failures and `TreatmentPlanItemDemoSeederTest`. That last one is chance, not this table: it looks for `1500` in audit rows and a random integrity hash contained it (`...41500c...`). It passed alone.
- Copy of the development database: migrate, permission sync and demo seed clean; 2 draft invoices with 2 lines totalling 200; foreign key check empty; real database unchanged.
- PHPStan and Pint clean on this step's service, policy, request, controller, route and test files.

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 15 Pagination.
14 Filtering: proposed N/A, the list is already one invoice's lines and no filter is in the sheet. 19 Delete/restore is partly here (draft line removal, no restore) and is proposed after the screen.

## Step 4 acceptance recorded on 21 December 2026

The owner replied **"Confirm N/A and accept"**: 06 to 13 and 15 are accepted on the evidence above. 14 Filtering is N/A: the list is already one invoice's lines and the sheet asks for no filter. Step 5 has not started.

## Step 5 evidence | 21 December 2026

**Built:**
- `resources/js/components/invoice-lines.tsx`, shown inside the invoice on the Invoices page: list with tax and line total, add (typed or billed procedure), edit, remove with confirmation, search and 10 per page.
- `InvoiceController` sends the lines and choices: lines only with line view permission; procedures and tax codes only for a draft the user may change.
- States: no access, no lines, no match, loading, field errors. Only drafts offer changes. A tax code that no longer applies stays selected and marked, so saving cannot drop the tax unnoticed.
- 33 keys added to `lang/fa-AF.json` and `lang/ps-AF.json` (machine drafted, need native review). No export or print (decision 12).

**Runs:**
- `tests/frontend/invoice-lines.test.tsx` (6 tests); full Vitest 83 files, 402 tests pass; `tsc --noEmit` clean; build passes.
- Invoice PHP tests: 32 pass, including a new one for what the page sends by permission and state.
- Full PHP suite: 1600 tests, 1500 passed, 30813 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: unchanged result (2 lines, totals 200, foreign key check empty); real database unchanged.
- Pint and PHPStan clean on the PHP files of this step.

**Not checked:** the screen in a real browser (layout and right to left are covered only by tests).

Proposed for acceptance: 16 React UI, 17 Create, 18 Update, 19 Delete/restore (draft line removal; there is no restore), 20 Localization.
21 Exports: proposed N/A (decision 12).

## Step 5 acceptance recorded on 21 December 2026

The owner replied **"Confirm N/A and accept"**: 16 to 20 are accepted on the evidence above (19 is draft line removal; there is no restore). 21 Exports is N/A: decision 12 approved no export or print. Step 6 has not started.

## Step 6 evidence | 21 December 2026

**Sheet cases and the tests that cover them** (S = `InvoiceItemSchemaTest`, A = `InvoiceItemAccessTest`):

| Case | Test | Result |
| --- | --- | --- |
| Valid create and update audited | A `accept_create_and_update_are_audited_with_field_names_only` (new), `manual_and_procedure_lines_drive_the_totals` | pass |
| Another clinic's record link rejected | A `other_clinics_and_missing_permissions`, `invalid_lines` (tax code of another country), S `parents_text_quantity_and_money_rules` | pass |
| Rounding follows currency | A `accept_line_and_invoice_rounding_follow_the_currency` (new: AFN, JPY, KWD through the routes), `calculation_rounds_half_up` | pass |
| Other clinic cannot read or change | A `other_clinics_and_missing_permissions`, `accept_cross_clinic_urls_and_a_revoked_membership` (new) | pass |
| One billing per procedure, only billable ones | A `accept_only_a_billable_procedure` (new), `billing_once_removal`, S `only_a_billable_procedure`, `a_billed_procedure_cannot_be_entered_in_error` | pass |
| Draft only | A `invalid_lines`, S `lines_change_only_while_the_invoice_is_a_draft` | pass |

**Concurrency probe** on disposable SQLite copies with the app's own settings (8 processes; each bills the same procedure on its own draft and adds 5 lines to one shared draft; 3 rounds): every round billed the procedure exactly once with 7 clean refusals, added all 40 shared lines, shared total 400 equal to the sum of its lines, 41 line audits, foreign key check empty, no locked-database errors; real database unchanged.

**Runs:**
- `InvoiceItemSchemaTest` and `InvoiceItemAccessTest`: 18 tests, 348 assertions, pass; PHPStan and Pint clean on the changed test file.
- Full PHP suite: 1604 tests, 1504 passed, 30859 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Vitest, `tsc` and build as in Step 5 (no frontend change since): 402 tests pass.
- Copy of the development database: 2 lines, totals 200, foreign key check empty; real database unchanged.

**Not covered:** PostgreSQL (these migrations are SQLite only; decision 14); the screen in a real browser.

Proposed for acceptance: 22 Automated tests, 23 Acceptance tests.

## Step 6 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 6"**: 22 Automated tests and 23 Acceptance tests are accepted on the SQLite evidence above. Step 7 (close) has not started.

## Step 7 close-out check | 21 December 2026

**State:** 01 to 13, 15 to 20, 22 and 23 accepted; 14 and 21 N/A with reasons; 24 Close waits for the owner.

**Re-checked now:** this table's files are present; Pint and PHPStan clean on the PHP ones; invoice, session procedure and clinic room tests 69 pass (1511 assertions); invoice Vitest 13 pass; the real development database has no `invoice_items` table. The last full PHP suite (Step 6, 1604 tests) had only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.

**Changes outside this table:** 083 issue now requires matching lines and applicable tax codes (and its test adds a line); 079 gives a message for a billed procedure and the database refuses "entered in error"; `ClinicRoomAccessTest` drops `invoice_items` before `session_procedures`.

**Stays open after closing:**
- The real development database lacks the migration, the permission sync and the demo lines (needs a backup and the owner's word).
- No role holds `clinic.invoice_items.view|create|update`.
- Dari and Pashto strings are machine drafted and need native review.
- The screen has not been checked in a real browser.
- SQLite only; PostgreSQL is not supported by these finance tables.
- `tax_codes` (P01.10) is still "Awaiting approval" (decision 13).
- A later migration that rebuilds `session_procedures`, `treatment_sessions`, `invoices` or `currencies` must drop and recreate this table's triggers.
- `TreatmentPlanItemDemoSeederTest` can fail by chance (it searches audit rows for `1500`, which a random hash can contain).
- Nothing is committed.

Next table in order: 085 `invoice_item_teeth`; not opened without the owner's go-ahead.

## Closed on 21 December 2026

The owner replied **"Approve and close"**: 24 Close is accepted and table 084 `invoice_items` is closed. The items listed as open in the Step 7 check stay open. Table 085 has not been opened.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering (N/A) | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

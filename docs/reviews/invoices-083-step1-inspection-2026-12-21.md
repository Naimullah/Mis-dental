# 083 invoices | Step 1 inspection | 21 December 2026

Sheet: R1.7, S09 Patient billing, receipts & refunds, size L (4 days, working days 134-137), **protected** lifecycle (no routine soft delete of signed, posted or evidentiary rows). Needs: clinic_branches, clinic_legal_entities, clinics, currencies, locales, patients, users. Used later by: invoice_items, payment_allocations, discounts, patient_credit_notes. Next table: 84 invoice_items.

**Note on order:** table 081 is closed and **082 payment_methods has not been opened**. Invoices does not list it as needed, so 083 can proceed; 082 stays outstanding.

Status: Closed on 21 December 2026. 01 to 24 done (19 and 21 N/A). PostgreSQL concurrency test waived by the owner, not run.

## Findings

**New app.** There is no `invoices` migration, model, route, service, page, permission or translation of this table. These parts already exist and will be **reused, not rebuilt**:
- numbering: `DocumentType::Invoice`, the numbering policies (067, closed), the sequences and `DocumentNumberAllocator` (068, closed on SQLite), and demo invoice policies;
- `branch_settings.invoice_due_days` (0 to 365);
- `currencies.minor_units` for rounding, the event-history pattern of session procedures, and branch-scoped permissions and signed audit.

**Legacy app (`D:\dental\dentalMIS`).** No invoice table, model, route or page. Only permission codes in `RbacSeeder` (`finance.invoices.view`, `finance.payments.receive`, `finance.payments.reverse`, `finance.discounts.approve`). **There are no legacy fields to list or carry over.**

**Dependencies:**

| Needed | State |
|---|---|
| `clinics` | built and used by later tables; I found no written close record |
| `clinic_branches` | built; Step 2 approval on record, not final acceptance |
| `clinic_legal_entities` | built; listed as partial, no final sign-off record |
| `currencies`, `locales` | SQLite acceptance on record (7 December) |
| `patients`, `users` | built; no written close record found |

**PostgreSQL (important).** The sheet says to keep this table open until "concurrent issue gives no duplicate number" passes on PostgreSQL. This app cannot run that today: the earlier migrations are SQLite-only and `DocumentNumberAllocator` refuses any other database. Passing it means a PostgreSQL port of the schema and the allocator, which is its own piece of work.

## Proposed design

### Columns
The sheet's 18 (`id`, `clinic_id`, `branch_id`, `legal_entity_id`, `patient_id`, `invoice_no`, `issue_date`, `due_date`, `currency_code`, `status`, `subtotal_snapshot`, `discount_total_snapshot`, `tax_total_snapshot`, `grand_total_snapshot`, `notes`, `issued_by`, `issued_at`, `created_at`), **both optional ones** (`issue_locale_code`, `issue_time_zone`), plus `created_by` and `updated_at`.

Keys: composite tenant foreign keys to branch, legal entity and patient; `UNIQUE (clinic_id, invoice_no)`; `UNIQUE (clinic_id, id)` for the later tables; indexes on every foreign key and on status. Money is `NUMERIC(19,4)`, never negative, `grand = subtotal - discount + tax`, `discount <= subtotal`, and no more decimals than the currency's minor units.

A second, append-only table `invoice_events` (from state, to state, who, when, void reason) keeps the history.

### States

| From | To | How |
|---|---|---|
| (new) | draft | Create |
| draft | issued | button **Issue** |
| draft | void | button **Void** with reason |
| issued | void | button **Void** with reason, only while unpaid |
| issued, partly_paid, paid | partly_paid, paid, issued | only by the later payment tables, no button now |
| issued, partly_paid, paid | credited | only by the later credit-note table, no button now |

`void` and `credited` are final. **No invoice is ever deleted**, drafts included.

### Decisions I need from you

1. **Columns.** The 18, both optional columns, plus `created_by`, `updated_at` and the `invoice_events` table. *Recommended: yes.*
2. **States** as in the table above. *Recommended: yes.*
3. **Totals before items exist.** Line items are table 084. Totals are never typed by hand: a draft holds 0 until 084 adds lines. Issue is refused while the grand total is 0. The issue logic is built and tested now with test totals, so **no real invoice can be issued until 084**. *Recommended: yes. Alternative: leave Issue out until 084.*
4. **Branch, entity, patient, currency.** The branch and its registered legal entity come from the page you are on; the patient must be visible to that branch and not merged (a deceased patient may still be billed); currency defaults to the branch's and must be active. All four are fixed after creation. *Recommended: yes.*
5. **Issue.** Number taken from the branch's invoice numbering policy at issue only; `issue_date` is today in the branch's time zone (no back-dating); `due_date` defaults from `invoice_due_days` and cannot precede the issue date; locale and time zone are copied from the branch. After issue only the status can change. A voided invoice keeps its number, which is never reused. *Recommended: yes.*
6. **Permissions** (branch-scoped, default deny, granted to no role): `clinic.invoices.view`, `.create`, `.update`, `.issue`, `.void`. *Recommended: yes.*
7. **Audit.** `invoice.created|updated|issued|voided` with ids, states and the number; never notes, amounts or the void reason. Notes are never logged, searched or listed. *Recommended: yes.*
8. **Screen.** A new **Invoices** page: list with search (invoice number, patient number or name), filters (status, currency, date), sorting and paging; draft create and edit; detail with one button per action; English, Dari and Pashto, right to left. No export or print in this table. *Recommended: yes.*
9. **PostgreSQL.** Build and test on SQLite, then **keep 083 open** at Step 7, as the sheet says, unless you choose to waive the concurrency test then. *Recommended: yes; 084 can still proceed.*
10. **Seed.** Demo-only draft invoices (zero totals) in `database/migrations/finance/` and a finance seeder. *Recommended: yes.*

## Step 2 approval recorded on 21 December 2026

The owner replied **"Approve as recommended"**. All ten recommendations are approved as written: (1) the 18 columns, both optional ones, created_by, updated_at and the append-only invoice_events table; (2) the states and allowed changes in the table above, no deletes; (3) Issue built now, totals never typed, issue refused while the grand total is 0; (4) branch, entity, patient and currency rules, deceased patients may be billed, merged may not; (5) numbering, dates and immutability on issue; (6) permissions clinic.invoices.view, .create, .update, .issue, .void, no role granted; (7) audit without notes, amounts or void reason; (8) new Invoices page, no export or print; (9) 083 stays open at Step 7 for the PostgreSQL concurrency test unless the owner waives it then; 084 can still proceed; (10) demo draft invoices only. Step 3 has not started and waits for "Start Step 3".

## Step 3 evidence | 21 December 2026

**Built** (additive):
- `database/migrations/finance/2026_12_21_120000_create_invoices_table.php`: `invoices` (the 18 columns, both optional ones, `created_by`, `updated_at`) and append-only `invoice_events`. Tenant keys to branch, legal entity and patient; `UNIQUE (clinic_id, invoice_no)` and `(clinic_id, id)`; money bounds, total equation and currency decimals; issue fields set all together; triggers for draft start, fixed identity, the allowed state moves, frozen content after issue, final void and credited, and no delete. SQLite only.
- `app/Enums/InvoiceStatus.php`, `app/Models/Finance/Invoice.php` (notes hidden, delete refused) and `InvoiceEvent.php`, `database/factories/Finance/InvoiceFactory.php`.
- `database/seeders/Finance/DemoInvoiceSeeder.php` (local and testing only; one draft per demo clinic, zero totals, event and audit), registered in `DemoDataSeeder`.
- `tests/Feature/InvoiceSchemaTest.php`.

Left to the Step 4 service (the database does not enforce them): registered legal entity, patient visible to the branch and not merged, active currency, numbering, issue date and time zone, writing an event with each change.

**Runs:**
- `InvoiceSchemaTest`: 8 tests, 163 assertions, pass.
- Full PHP suite: 1573 tests, 1473 passed, 30128 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrated through 083, permission sync and demo seed clean; 2 draft invoices, 2 events, 2 audit rows, foreign key check empty; copy deleted; real database unchanged.
- Pint and PHPStan clean on this table's own files.

**Concurrent work:** while this step was built, someone else was building 082 `payment_methods` in the same folder (its migration carries the timestamp `2026_12_21_110000`, so mine was renumbered to `120000`). Shared files (`Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `DemoDataSeeder.php` and others) were edited by both. The full suite and the database copy above include that work as it stood at the time; I did not review or change it.

Proposed for acceptance: 03 Migration, 04 Model, 05 DB integrity.

## Step 3 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 3"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above, with the concurrent 082 work on record. Step 4 has not started and waits for "Start Step 4".

## Step 4 evidence | 21 December 2026

**Built:**
- Permissions `clinic.invoices.view|create|update|issue|void` (branch-scoped, no role holds them; issue and void are Critical).
- `app/Policies/InvoicePolicy.php`, `app/Services/Finance/InvoiceService.php`, `app/Http/Requests/Finance/InvoiceRequest.php`, `app/Http/Controllers/Clinic/Finance/InvoiceController.php`, `routes/invoices.php` (list, one invoice, create, edit, issue, void; no delete). JSON only; the page is Step 5.
- Additive edits to `Permission.php`, `config/permissions.php` and `bootstrap/app.php` (route file, access-denied page list).
- `tests/Feature/InvoiceAccessTest.php`.

**How the approved decisions are applied:** legal entity and branch come from the route; the patient must be one the branch may see and not merged; issue takes the number from the branch's numbering policy inside the issue transaction, sets today in the branch time zone, fills the due date from `invoice_due_days`, and copies the branch language and time zone. Audit rows carry ids, states, number and due date, never notes, amounts or the void reason.

**Choices made in this step, for you to confirm:**
1. A branch's invoices stay listed, with the patient's number and name, even if the patient's access to that branch later ends. Creating and issuing still require access.
2. Issue is also refused if the branch is closed, its legal entity changed since the draft, or its language or time zone is empty.
3. A draft due date earlier than today refuses issue until it is changed.

**Runs:**
- `InvoiceSchemaTest` and `InvoiceAccessTest`: 15 tests, 311 assertions, pass.
- Full PHP suite: 1583 tests, 1483 passed, 30401 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrate, permission sync and demo seed clean; copy deleted; real database unchanged.
- Pint and PHPStan clean on this table's files.

**Not covered:** concurrent issue on PostgreSQL (Step 6 or Step 7); invoice totals until table 084; the 082 work in the same folder was not reviewed.

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP.

## Step 4 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 4"** to a question that named the three choices made in the step: all three stand, and 06 Validation, 07 Service, 08 Authorization, 09 Audit and 10 HTTP are accepted on the evidence above. Step 5 has not started and waits for "Start Step 5".

## Step 5 evidence | 21 December 2026

**Built:**
- `resources/js/pages/clinic/invoices/index.tsx`: list with search, status, currency and issue-date filters, sorting and paging; new draft with patient lookup (20 matches at most); one invoice with notes, totals and history; separate Edit, Issue (asks first; disabled at zero total) and Void (reason required) buttons. Loading, empty and validation states. No delete, restore, export or print.
- Controller serves the page to browsers and JSON to API calls; `InvoiceService::openable` and `billablePatients` added.
- Sidebar link "Invoices" (`invoicesUrl`), shown to holders of `clinic.invoices.view`; additive edits to `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`.
- 39 strings added to each of `lang/fa-AF.json` and `lang/ps-AF.json`. **Machine-drafted: need native review.**
- `tests/frontend/invoices.test.tsx` and one page test in `InvoiceAccessTest`.

**Runs:**
- Page Vitest 7 pass; full Vitest 82 files, 396 tests pass; `tsc` clean; `npm run build` ok.
- `InvoiceSchemaTest` and `InvoiceAccessTest`: 16 tests, 368 assertions, pass.
- Full PHP suite: 1584 tests, 1484 passed, 30470 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Pint and PHPStan clean on the edited PHP files. ESLint could not run (the project has no `eslint.config.*`).

**Not checked:** the screen in a real browser; right-to-left layout is only checked by the `dir` attribute in tests. The 082 work in the same folder was not reviewed.

Proposed for acceptance: 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update, 20 Localization (machine-drafted, native review open). 19 Delete / restore and 21 Exports are proposed as N/A: invoices are never deleted (decision 2) and have no export or print (decision 8).

## Step 5 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 5"** to the question "Accept Step 5, with 19 and 21 as N/A?": 11 to 18 and 20 are accepted on the evidence above. 19 Delete / restore is N/A (invoices are never deleted, decision 2) and 21 Exports is N/A (no export or print, decision 8). Native review of Dari and Pashto and a check in a real browser stay open. Step 6 has not started and waits for "Start Step 6".

## Step 6 evidence | 21 December 2026

**Sheet cases and the tests that cover them** (S = `InvoiceSchemaTest`, A = `InvoiceAccessTest`):

| Case | Test | Result |
| --- | --- | --- |
| Valid create and update audited | A `create_update_issue_and_void_succeed_and_are_audited` | pass |
| Another clinic's record link rejected | A `other_clinics_and_branches`, S `parents_are_restrictive_and_tenant_safe` | pass |
| Duplicate `invoice_no` rejected | S `drafts_issue_and_number_rules`, A `number_already_used_in_the_clinic` (new) | pass |
| Invalid state change rejected | A `invalid_input_and_invalid_state_changes`, S `enum_matches_the_database_moves` | pass |
| Rounding follows currency | S `money_bounds_totals_and_currency_decimals` (AFN, JPY, KWD) | pass, at database level; line rounding belongs to 084 |
| Other clinic cannot read or change | A `other_clinics_and_branches` | pass |
| User without branch denied | A `each_action_needs_its_own_permission`, `ended_membership_or_closed_branch` (new) | pass |
| Issued invoice cannot be edited | A `invalid_input_and_invalid_state_changes`, S `an_issued_invoice_never_changes` | pass |
| Concurrent issue: no duplicate number (PostgreSQL) | **not run**, see below | open |

**Concurrency on PostgreSQL cannot be run:** these migrations refuse any database but SQLite, and `DocumentNumberAllocator` does too. A disposable PostgreSQL database would not be enough without PostgreSQL support.

**Concurrency probe on disposable SQLite copies** (8 processes, each issuing one shared draft and 5 of its own; 3 rounds each):

| Database settings | Issued per round | Failed per round | Duplicates / gaps | Shared draft issued |
| --- | --- | --- | --- | --- |
| As the app is configured | 15 of 41 | 33 "database is locked" | none | once |
| `transaction_mode` IMMEDIATE, `busy_timeout` 10000 (set inside the probe only) | 41 of 41 | 7 clean refusals of the shared draft | none | once |

**Finding:** as configured, several users issuing at the same moment get server errors. Data stays correct (a failed issue takes no number). The cause is `config/database.php` (`DEFERRED` transactions), so it very likely affects other transactional writes too; only invoice issue was probed. **The config was not changed**: it applies to the whole app and needs the owner's decision.

**Runs:**
- `InvoiceSchemaTest` and `InvoiceAccessTest`: 18 tests, 382 assertions, pass.
- Full PHP suite: 1586 tests, 1486 passed, 30484 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Vitest (run in Step 5, no frontend change since): 82 files, 396 tests pass.
- Pint and PHPStan clean on the edited test file. Real database unchanged by the probe; copies deleted.

Proposed for acceptance: 22 Automated tests, 23 Acceptance tests (SQLite). The PostgreSQL case stays open.

## Step 6 acceptance recorded on 21 December 2026

The owner replied **"Accept and apply fix"**: 22 Automated tests and 23 Acceptance tests are accepted on the SQLite evidence above, and the owner approved setting `transaction_mode` IMMEDIATE and `busy_timeout` 10000 in `config/database.php`. The PostgreSQL concurrency case is not waived by this reply and stays open. Step 7 (close) has not started.

## Locking fix applied | 21 December 2026

Approved by the owner ("Accept and apply fix"). This is an app-wide change, not only for invoices.

- `config/database.php`, `sqlite`: `busy_timeout` 10000 (was null), `transaction_mode` IMMEDIATE (was DEFERRED).
- Probe repeated with the app's own settings: 3 rounds, 41 of 41 issued each, 7 clean refusals of the shared draft, no duplicate or skipped number; real database unchanged.
- One existing test failed with the new setting and was changed: `PatientBranchAccessServiceConcurrencyTest` made both workers wait for each other inside their transactions, which cannot happen when SQLite runs one writer at a time. The wait now happens just before the call; it still expects one grant committed, one refused and one signed event. It passed 3 times in a row. It now shows the outcome of two calls started together, not two transactions held open at once.
- Full PHP suite after both changes: 1586 tests, 1486 passed, 30484 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- A request that waits more than 10 seconds for the write lock still fails.

## Step 7 close-out check | 21 December 2026

**State:** 01 to 18, 20, 22 and 23 accepted; 19 and 21 N/A with reasons; 24 Close waits for the owner.

**Final runs:**
- `InvoiceSchemaTest`, `InvoiceAccessTest`, `PatientBranchAccessServiceConcurrencyTest`: 19 tests, 396 assertions, pass. Page Vitest 7 pass; `tsc` clean; 6 invoice routes; no delete route.
- Latest full PHP suite (after the locking fix): 1586 tests, 1486 passed; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrate, permission sync and demo seed clean, foreign key check empty; copy deleted; real database unchanged.

**Open at close:**
1. **PostgreSQL concurrent-issue case (sheet Step 6): not run.** The invoice tables and number allocator support SQLite only. Decision 9 keeps 083 open for it unless the owner waives it. The SQLite probe is the only concurrency evidence.
2. Real development database: not migrated, no permission sync, no demo seed (needs a backup and the owner's word).
3. No role holds `clinic.invoices.*`, so only roles the owner grants can use the screen.
4. No invoice can be issued until table 084 `invoice_items` sets totals.
5. Dari and Pashto strings are machine-drafted and need native review.
6. The screen and right-to-left layout are not checked in a real browser.
7. Nothing is committed (git reports dubious ownership).
8. 082 `payment_methods` was built in the same folder by other work and edited shared files; it was not reviewed here.

## Close recorded on 21 December 2026

The owner replied **"Approve and close"** to the question "Close 083 and waive the PostgreSQL case?". 24 Close is ticked and table 083 `invoices` is closed. **The PostgreSQL concurrent-issue test is waived by the owner; it was not run.** Concurrency evidence is the SQLite probe only. The other items under "Open at close" remain open.

## Questions for the owner (step 2)

1. Approve the columns and the history table? (1)
2. Approve the states and allowed changes? (2)
3. Approve building Issue now, unusable until 084? (3)
4. Approve the branch, entity, patient and currency rules, including billing deceased patients? (4)
5. Approve the issue, numbering and immutability rules? (5)
6. Approve the five permissions? (6)
7. Approve the audit limits? (7)
8. Approve the page, with no export or print? (8)
9. Approve keeping 083 open for the PostgreSQL test? (9)
10. Approve the demo drafts? (10)

Reply "Approve as recommended" or give changes. Nothing is built until you approve.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [N/A] 19 Delete / restore | [x] 20 Localization
[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

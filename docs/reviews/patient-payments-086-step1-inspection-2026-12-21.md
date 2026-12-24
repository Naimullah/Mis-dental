# 086 patient_payments | Owner review | 21 December 2026

The application has no dedicated migration, model, route, service or React page. Reuse PaymentMethodService, FinancialAccountService, receipt numbering, currency precision and signed audits. Replace temporary payment fixtures in the finance tests when the real table lands.

The legacy source and database.sqlite and p03_dev.sqlite contain no matching table or fields. RbacSeeder lists finance.payments.receive and finance.payments.reverse.

Reviews 081 and 083 document financial account closure and SQLite currency acceptance. Final acceptance remains unverified for clinics, clinic_branches (schema approved), patients and users. Review 082 records payment method closure.

## Payment proposal

Use the 15 fields in sheet 086 with reversed_at nullable. Require both reversal fields only when reversed. Restrict reversal_reason and exclude its value from logs and audit data. Add required idempotency_key VARCHAR(80). Enforce clinic uniqueness separately for receipt and key, tenant foreign keys, positive amounts and currency precision.

Allow edits while pending, then post once and allow one reasoned reversal. Keep posted details immutable. Correct by new record. Keep refunds and allocations separate. Deny by default with separate grants for view, create, update, post, reverse and reading reversal reasons.

## Balance proposal approved at Step 2

One row per account with required clinic_id BIGINT and financial_account_id BIGINT as composite primary key and foreign key to financial_accounts(clinic_id, id), balance NUMERIC(19,4) default zero and updated_at TIMESTAMPTZ required. Derive currency from the immutable account currency. Initialize at zero only for accounts with no prior activity. Post and reverse within the payment transaction, preserving any existing balance. Test exact arithmetic on SQLite.

Owner granted Step 2 approval in chat on 21 December 2026 for the proposal including balances. 02 accepted. Outstanding dependency close records remain unverified. Proposed N/A for 19 because evidence is protected and 21 because exports are outside the requested workflow.

## Implementation review | 21 December 2026

The additive SQLite migration creates patient_payments and account_balances. Pending edits are limited to amount and external reference. Receipt numbers are allocated on creation because receipt_no is required. The account determines the currency. Idempotency is clinic-wide. A conflicting payload is rejected. Posting and reversal update the balance in the signed audit transaction. The service rejects amounts that cannot round-trip through SQLite numeric storage. Reversal reasons are hidden unless separately authorized.

The branch page at /clinics/{clinic}/branches/{branch}/patient-payments includes receipt and reference search, status filters, sorting and 20-row pages. The permission catalog defaults to deny. DemoPatientPaymentSeeder is opt-in for local and test environments. Existing account and method tests isolate their temporary schemas.

### Verification

- In-memory SQLite PatientPaymentAccessTest passed 6 tests with 72 assertions, including demo data, repeat requests, duplicate receipt protection, cross-clinic reads and writes, rounding, reversal, nonzero balances, audit rollback, protected deletion and restricted reasons.
- Combined PHP run passed 54 tests with 1,111 assertions including those six, PaymentMethodAccessTest, FinancialAccountAccessTest, InvoiceAccessTest, FinancialAccountSchemaTest, PaymentMethodSchemaTest and PermissionCatalogTest.
- Two frontend tests passed for Dari and Pashto RTL controls in happy-dom. TypeScript no-emit and git diff --check passed. No live browser or PostgreSQL run.
- No existing deployment was migrated or seeded. Prerequisite sign-off gaps remain as recorded above.

### Owner acceptance

Only 02 is marked accepted. 01 and 03 through 18, 20 and 22 have implementation or inspection evidence for review. 19 and 21 await confirmation of the N/A reasons above. 23 and 24 await owner acceptance and closure. During acceptance, verify that authorized staff can find a patient, create and edit a pending payment, post once and reverse once. Check balance restoration and historical visibility with and without reason access. Confirm the denied page and both RTL layouts in a browser. Table 087 remains untouched.

## Step 1 inspection against sheet 086 | 22 December 2026 (table 086 session, read only)

The sheet says "reported partly done: write what exists and what is missing, do not rebuild". Nothing was changed by this inspection. **Another session built the table and this note on 21 December; I cannot see the Step 2 approval the note above says was given in chat, so no checkpoint is ticked here.** The 087 migration, service and tests (`payment_allocations`) were also already written by that work.

### What exists

| Part | State |
| --- | --- |
| Migration `finance/2026_12_21_150000_create_patient_payments_table.php` | All 16 columns of the sheet, plus a second table `account_balances`. Composite tenant keys on patient, branch and account; unique receipt number and unique idempotency key per clinic; money, status and reversal checks; triggers for insert, state path and no deletes. SQLite only |
| Model, enum, factory | `PatientPayment`, `PatientPaymentStatus` (pending, posted, reversed), `PatientPaymentFactory` |
| Permissions | `clinic.patient_payments.view`, `create`, `update`, `post`, `reverse`, `view_reversal_reason` (six; the sheet names three) |
| Service, request, policy, controller, routes | `PatientPaymentService` (create with idempotency and receipt numbering, edit while pending, post, reverse, balance update in the audit transaction), `PatientPaymentRequest`, `PatientPaymentPolicy`, `PatientPaymentController`, `routes/patient-payments.php` |
| Screen | `pages/clinic/patient-payments/index.tsx` (search, status filter, sort, 20-row pages, one button per action, idempotency key per form); 28 Dari and Pashto keys each |
| Demo data | `DemoPatientPaymentSeeder` |
| Tests | `PatientPaymentAccessTest` (6), `patient-payments.test.tsx` (2). Today: 48 payment, account, method and allocation PHP tests run (46 pass; the 2 skipped are 087 concurrency tests) and the 2 Vitest tests pass |

### Legacy (`D:\dental\dentalMIS`)

No payment, receipt, balance or refund table in its migrations; only the permission codes `finance.payments.receive` and `finance.payments.reverse` in `RbacSeeder`. No fields to carry over.

### Sign-off of the six needed tables (module review, 5.1 CRUD inspection, "Dependency inspection")

clinics, clinic_branches and users: SQLite accepted. patients: 22 of 22 owner accepted on disposable SQLite (persistent deployment pending). currencies: accepted as is, SQLite only. financial_accounts: closed 21 December (081). payment_methods: closed per review 082. So the other note's "unverified" is out of date for four of them.

### What is missing or different from the sheet

1. **`reversed_at` is nullable** (set only when reversed); the sheet says required, which cannot hold for pending and posted rows.
2. **`account_balances` is an extra table** not on the sheet, added so "update account_balances in the same transaction" has somewhere to land. It is checked by the service, not by the database.
3. **A pending payment can never be discarded.** The database refuses every delete, so a wrong pending row can only be posted and reversed. The sheet says draft deletion needs explicit approval.
4. **The demo seeder is not in `DemoDataSeeder`**, unlike every earlier table.
5. **Six permissions instead of three**, with post and reverse separate and reversal reasons readable only with their own grant.
6. **Receipt numbers** need an active receipt numbering policy at the branch (the allocator is used on create).
7. **"Refunded" in the sheet's state path is not a state here**; refunds stay in their own table.
8. **Dari and Pashto text** is machine drafted; the screen was never viewed by a person; PostgreSQL is not supported.
9. **Not re-run today:** the full PHP and Vitest suites and the dev-database copy check.

### Decisions needed to complete Step 2 (please answer in this chat)

1. Accept the 16 columns as built, with `reversed_at` nullable.
2. Accept `account_balances` as an additive table.
3. Accept the states pending, posted, reversed, with edits (amount, reference) only while pending and one reasoned reversal; and decide whether a pending payment may be **discarded** (a new "void pending" step) or must be posted and reversed.
4. Accept the six permissions and receipt numbering by branch policy.
5. Accept N/A for 19 (protected, nothing deleted) and 21 (no export).

## Step 2 approval recorded on 22 December 2026 (this chat)

The owner replied **"Approve as recommended"** to the question "Approve the 086 design as built?": the 16 columns with `reversed_at` nullable, the additive `account_balances` table, the states pending, posted and reversed with edits only while pending and one reasoned reversal, the six permissions with receipt numbering by branch policy, and N/A for 19 and 21 are approved **as built**. No discard step for a pending payment is added: it stays post-then-reverse. 01 and 02 are accepted. The unregistered demo seeder, the re-runs of the full suites and the dev-database copy check are carried into Step 3. Step 3 has not started.

## Step 3 evidence | 22 December 2026 (table 086 session)

The migration, model, factory and demo seeder already existed (built by another session) and were checked, not rebuilt.

**Added:**
- `PatientPaymentSchemaTest` (7 tests, 112 assertions): replay and rollback refusal with rows, column list and indexes, model hiding the reversal reason and idempotency key; money, text, status, currency, method and foreign-key rules (21 bad values refused); cross-clinic patient, branch and account refused, receipt and key unique per clinic only; the state path (pending edits only amount and reference, posted then one reasoned reversal, reversed final, protected fields fixed); no deletes of payments and no removal of parents; `account_balances` one exact row per account of the clinic.
- `DemoPatientPaymentSeeder` is now registered in `DemoDataSeeder` after `PaymentMethodSeeder` (the gap noted at Step 1).

**Runs:**
- `PatientPaymentSchemaTest` and `PatientPaymentAccessTest`: 13 tests, 184 assertions pass. Pint and PHPStan clean on the new test.
- Full PHP suite (folder quiet first): 1645 tests, 1542 passed, 3 skipped, 31667 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Payment Vitest: 2 pass.
- Copy of the development database: migrate, permission sync and the full demo seed clean; 2 payments, 2 invoices, 2 lines, 2 line teeth; foreign key check empty; real database unchanged.

**Not covered:** PostgreSQL (SQLite only); balances are kept by the service, not by a database rule (tested in `PatientPaymentAccessTest`).

## Step 3 acceptance recorded on 22 December 2026

The owner replied **"accept step 3"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above. Step 4 has not started.
## Step 4 evidence | 22 December 2026 (table 086 session)

The service, request, policy, controller and routes already existed (built by another session) and were reviewed, not rebuilt. Review findings: every query is limited to the clinic and the branch; create, edit, post and reverse each need the view permission plus their own; a repeated key with the same details creates one payment and with different details is refused; the balance moves inside the audit transaction; a payment with allocations cannot be reversed; the audit names changed fields only.

**Changes made:**
- **Search fix (controller):** `%` and `_` in the payment search and the patient lookup are now plain text, as in the other lists (before, `%` matched every row).
- **Typing only:** `@property` notes on `PatientPayment`, return types on the controller, and Pint style applied to the controller, which the other session wrote.
- **Closed branch:** a closed branch gives no access at all (403); a retired legal entity refuses a new payment (422).

**Added to `PatientPaymentAccessTest` (now 9 tests):**
- each action needs the view permission plus its own, and no other grant opens it;
- 20 bad inputs refused (amounts, text lengths, unknown or inactive method, account, unexpected fields), and rounding half up per currency (AFN 2 decimals, JPY none; an amount rounding to zero refused);
- the audit holds only branch, status, account and changed field names, never amounts, the reason, the key or the reference; search treats wildcards as text.

**Runs:**
- Payment and allocation PHP tests: 25 run, 23 pass, 2 skipped (087 concurrency); payment tests alone 16 pass, 259 assertions.
- Full PHP suite (folder quiet first): 1651 tests, 1548 passed, 3 skipped, 31891 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Pint and PHPStan clean on the three changed files.

**Not covered here:** a concurrency run of two simultaneous posts or reversals (Step 6); the Dari and Pashto text and the screen (Step 5).

## Step 4 acceptance recorded on 22 December 2026

The owner replied **"accept step 4"**: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 14 Filtering and 15 Pagination are accepted on the evidence above (the list already has search, status filter, sort and 20-row pages, so none is N/A). Step 5 has not started.
## Step 5 evidence | 22 December 2026 (table 086 session)

The page `pages/clinic/patient-payments/index.tsx` already existed (built by another session) with a search, status filter, sort, 20-row pages, one named button per action, an idempotency key per form and Dari and Pashto labels. It was reviewed and improved, not rebuilt.

**Changes:**
- Field-level validation: amount, reference, patient, account, method and reversal reason show their own message; other messages stay in one banner (before, everything was one joined banner).
- "Post payment" asks for confirmation first (it cannot be undone except by reversal). One new key in each of `lang/fa-AF.json` and `lang/ps-AF.json` (machine drafted, needs native review).
- Amounts show the currency's decimals (the controller now sends `minorUnits`): `10.00 AFN`, `101 JPY` (before, `10.0000`). The edit form starts from the same value.
- The idempotency key falls back when `crypto.randomUUID` is missing (a plain http page); edit and reverse buttons are disabled while a call runs.

**Checked and unchanged:** loading text, empty state, no actions without permission, the forbidden page for a user without access (new PHP test), right to left (`dir` on the page, left-to-right amounts, `bdi` around receipt and reference).

**Runs:**
- `patient-payments.test.tsx`: 8 tests (RTL in Dari and Pashto, empty and denied states, currency decimals, loading and field errors, key kept on a repeat and changed after success, post confirmation, edit and reverse payloads, search and paging, every label has Dari and Pashto text).
- Full Vitest: 86 files, 430 tests pass; `tsc --noEmit` clean; build passes.
- `PatientPaymentAccessTest`: 10 tests pass (new: currency decimals sent to the page, forbidden page).
- Full PHP suite (folder quiet first): 1652 tests, 1549 passed, 3 skipped, 31910 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrate, permission sync and demo seed clean; 2 payments; foreign key check empty; real database unchanged.
- Pint and PHPStan clean on the changed PHP files.

**Not done / limits:**
- The list shows "Patient #id", not a name or number. Showing names would touch the patient name redaction rules, so it is left for the owner's decision.
- No person has viewed the screen; the other session's headless browser render (for 085) was not repeated for this page.

Proposed for acceptance: 16 React UI, 17 Create, 18 Update, 20 Localization.
19 Delete / restore: proposed N/A, payments are protected and never deleted (reversal replaces deletion and is covered by 07).
21 Exports: proposed N/A, the approved workflow has no export.
## Step 5 acceptance recorded on 22 December 2026

The owner replied **"Confirm N/A and accept"**: 16, 17, 18 and 20 are accepted on the evidence above. 19 Delete / restore is N/A (payments are protected and never deleted; reversal replaces deletion) and 21 Exports is N/A (the approved workflow has no export). Showing the patient's name in the list was left open. 22 to 24 remain open.

## Step 6 evidence | 22 December 2026 (table 086 session)

**Sheet cases and the tests that cover them** (A = `PatientPaymentAccessTest`, S = `PatientPaymentSchemaTest`):

| Case | Test | Result |
| --- | --- | --- |
| Valid create and update succeeds and is audited | A `payment_lifecycle`, `audit_names_changed_fields_only_and_search_treats_wildcards_as_text` (create, update, post, reverse each audited, names only) | pass |
| Linking another clinic's record is rejected | A `scope` (patient, account), S `payments_cannot_cross_clinics...` (patient, branch, account at database level) | pass |
| Duplicate `receipt_no` is rejected | A `duplicate_receipt_rejected...`, S `payments_cannot_cross_clinics...` (also unique key per clinic) | pass |
| Invalid state change is rejected | A `payment_lifecycle`, S `the_state_path_and_protected_fields` | pass |
| Rounding follows the currency | A `invalid_input_is_refused_and_rounding_follows_the_currency` (AFN 2 decimals, JPY none, zero refused) | pass |
| Another clinic cannot read or change rows | A `scope`, `another_clinic_cannot_read_or_change_a_real_payment` (new: edit, post, reverse on a real payment id give 404; the first clinic's branch gives 403; payment and balance unchanged) | pass |
| Repeated request with the same key creates one payment | A `payment_lifecycle`, plus the probe below | pass |
| Reversal restores the balance | A `payment_lifecycle`, `nonzero_balance_and_multiple_payments`, plus the probe below | pass |

**Concurrency probe** on disposable SQLite copies of the development database with the app's own settings (8 processes; 3 rounds; each round ran four phases):
- **8 identical creates with one key:** 8 returned success, exactly 1 payment with that key, receipt numbers distinct.
- **8 posts of 8 different payments (1 to 8) on one account:** all 8 posted, balance exactly 36 (no lost update), 8 post audits.
- **8 posts of the same pending payment (100):** 1 posted, 7 refused cleanly; balance 136; 1 more audit.
- **8 reversals of that payment:** 1 reversed, 7 refused cleanly; balance back to 36; 1 reversal audit.
- Foreign key check empty and no "database is locked" error in any phase. (12 payments in a copy are 2 demo, 8 own, the shared one and the key one; the two demo receipts share a number across two clinics, which is allowed.)

**Runs:**
- `PatientPaymentAccessTest` 11 tests and `PatientPaymentSchemaTest` 7 tests pass; Pint and PHPStan clean.
- Full PHP suite (folder quiet first): 1653 tests, 1550 passed, 3 skipped, 31916 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Full Vitest, `tsc` and build: run in Step 5 (430 tests); no frontend change since.
- Copy of the development database: migrate, permission sync and demo seed clean; 2 payments; foreign key check empty.

**One finding about the real database file:** the last copy check printed "real db unchanged: NO", while the probe's own check a few minutes earlier said yes. The file's modification time was seconds old and its `sessions` table showed a login session active within the previous 17 seconds, so a running copy of the app wrote it. A read-only look shows the schema and migration list untouched (126 tables, 137 migrations, no invoice or payment tables; last migration `2026_12_20_110000`). The script's guard confirmed it was using the copy. This session did not write to the real database.

**Not covered:** PostgreSQL (SQLite only); no real browser check by a person.

Proposed for acceptance: 22 Automated tests, 23 Acceptance tests.
## Step 6 acceptance recorded on 22 December 2026

The owner replied **"Accept Step 6"**: 22 Automated tests and 23 Acceptance tests are accepted on the SQLite evidence above, including the note on the live app session that wrote to the real database file. Step 7 (close) has not started.

## Step 7 close-out check | 22 December 2026

**State:** 01 to 18, 20, 22 and 23 accepted; 19 and 21 N/A with reasons (payments are protected and never deleted, reversal replaces deletion; the approved workflow has no export); 24 Close waits for the owner.

**Re-checked now:** this table's files are present (14); Pint clean on all of them; PHPStan found 8 typing gaps in the service, request, factory and seeder that the earlier checks had not covered, now fixed (return types, `@property` notes, no behaviour change) so PHPStan is clean on all 14 PHP files; payment, allocation, account and method tests 61 run, 59 pass, 2 skipped; payment page Vitest 8 pass; the real development database has no `patient_payments` table. The last full PHP suite after those fixes: 1653 tests, 1550 passed, 3 skipped, 31922 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures. Full Vitest, `tsc` and build were run in Step 5 (430 tests).

**Changes outside this table:** none to closed tables. The demo seeder is now registered in `DemoDataSeeder`. Other work has since built table 087 on top (a payment with allocations cannot be reversed).

**Stays open after closing:**
- The real development database lacks the migrations, the permission sync and the demo payments (needs a backup and the owner's word). A live app session was writing to that file during Step 6, so a backup should be taken when it is idle.
- No role holds the six `clinic.patient_payments.*` permissions.
- Dari and Pashto strings are machine drafted and need native review.
- No person has viewed the screen.
- The payments list shows "Patient #id", not a name (needs the owner's decision on name redaction).
- A pending payment cannot be discarded; it can only be posted and reversed (decision recorded at Step 2).
- Balances are kept by the service, not by a database rule, and the account's "allow negative" flag is not applied (relevant when refunds arrive).
- SQLite only; PostgreSQL is not supported by these finance tables.
- `TreatmentPlanItemDemoSeederTest` can fail by chance (it searches audit rows for `1500`).
- Nothing is committed.

Next table in order: 087 `payment_allocations`; it has already been built by another session and is not part of this close.
## Closed on 22 December 2026

The owner replied **"Approve and close"**: 24 Close is accepted and table 086 `patient_payments` is closed (19 and 21 N/A). The items listed as open in the Step 7 check stay open. Table 087 `payment_allocations` is not part of this close and was not opened by this session.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

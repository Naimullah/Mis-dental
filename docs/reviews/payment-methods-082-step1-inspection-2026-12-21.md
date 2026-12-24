# 082 payment_methods | Closed | 21 December 2026

R1.7 · S09 Patient billing, receipts & refunds · Size S · Working day 133

**Status** — The owner accepted Step 6 and authorized Step 7 on 21 December 2026. The owner signed off on 21 December 2026. Table 082 is closed.

## 1. Inspection evidence

- Current Laravel project — searched migrations, models, services, routes, configuration, labels, UI and tests for payment method, type, mode and patient payment references. SQLite schema metadata was read without reading patient records. No existing payment method catalog or equivalent field was found among 126 tables. The branch invoice due period, document numbering policy, financial account and patient communication method have separate purposes.
- [FinancialAccountService](../../app/Services/Finance/FinancialAccountService.php#L27) anticipates patient_payments as a future dependency. [FinancialAccountAccessTest](../../tests/Feature/FinancialAccountAccessTest.php#L311) creates a temporary patient_payments table with only financial_account_id and drops it. Neither stores a method.
- Legacy D:\dental\dentalMIS — searched source, migrations, SQL, documentation and UI for payment method, mode, type, channel and patient payment equivalents. Inspected table and column metadata in database/database.sqlite (11 tables), database/p03_dev.sqlite (47 tables) and four p03_dev.sqlite backups (47 each). No matching legacy table or field was found. **Legacy fields to map — none identified.** No external legacy database was verified.
- No prerequisite table is required. The sheet says no later consumer but explicitly names patient_payments.payment_method. Treat that field as a future consumer of the stable code. Do not create patient_payments or invoices in this scope.

## 2. Approved design

Use one shared catalog because the supplied columns have no tenant key. A change affects all clinics. Staff and Clinical users with explicit view permission may read the catalog. Only explicitly authorized global maintainers may change it. Deny by default, including direct HTTP requests. Do not infer global write authority from a branch role.

| Column | Type | Proposed rules |
| --- | --- | --- |
| code | VARCHAR(40) | Required, non-incrementing primary key, uppercase ASCII letters, digits and underscores, starts with a letter, immutable and reserved after archival |
| english_name | VARCHAR(160) | Required, trimmed, nonblank |
| is_active | BOOLEAN | Required, explicit true or false |
| deleted_at | Nullable timestamp | Proposed addition for Laravel SoftDeletes |

No surrogate ID, tenant key, created_at or updated_at proposed. Enforce length, format and boolean integrity in SQLite as well as request validation. Keep historical references readable. Only active, unarchived codes may be selected for new payments. A future payment migration can reference payment_methods.code.

- Proposed protected seed codes — CASH (Cash), CARD (Card), BANK_TRANSFER (Bank transfer). Seed idempotently without overwriting edits or restoring archived rows. Use application language files for English, Dari and Pashto labels, with english_name as fallback for custom methods.
- Separate view, create, update, archive and restore permissions. No permanent delete endpoint. Prefer deactivation for referenced or protected codes. Deny archive for protected codes, dependencies or retention restrictions. Block archive when safety cannot be established. Restore only with explicit authorization and conflict checks. Restore inactive until re-enabled.
- Use form requests, a policy, a transactional service and audit records for each successful mutation. Roll back changes if audit recording fails.
- React list and create/edit form with code/name search, stable sorting, status filtering and pagination. Include loading, empty, forbidden and validation states, plus RTL checks. Export is proposed out of scope because the sheet requests no export. See the Step 7 export disposition.
- After approval, verify migration on in-memory SQLite, factory and seed behavior, valid create/update with audit, invalid data, denied access, archive/restore restrictions, search, pagination, localization and RTL. Review the diff and record actual results before owner sign-off. Stop before 083.

## 3. Schema evidence — 21 December 2026

- [SQLite migration](../../database/migrations/finance/2026_12_21_110000_create_payment_methods_table.php) uses the four approved fields and no foreign keys. A populated table cannot be dropped by rollback. Codes cannot change or be replaced. Protected codes cannot be archived. Archive requires an inactive record or an atomic update that also deactivates it. Restore leaves the method inactive.
- [Model](../../app/Models/Finance/PaymentMethod.php) uses a string key, boolean cast, active scope and SoftDeletes. The [factory](../../database/factories/Finance/PaymentMethodFactory.php) supports active and inactive methods.
- [Seeder](../../database/seeders/Finance/PaymentMethodSeeder.php) runs independently after project migrations or via DemoDataSeeder. The existing audit service signs each new seed insert in the same transaction. Reruns preserve edits. No development database migration or seed was performed.
- [Schema tests](../../tests/Feature/PaymentMethodSchemaTest.php) passed on in-memory SQLite, 5 tests and 74 assertions. Including financial account schema, access and migration discovery, 24 tests and 537 assertions passed. Pint and PHPStan passed on the five new PHP files.
## 4. Access and logic — 21 December 2026

- [Policy](../../app/Policies/PaymentMethodPolicy.php) uses explicit platform.payment_methods.view and an independent create, update, archive or restore grant for the requested change. No owner shortcut or open master-data switch. The separate clinic.payment_methods.view grant requires effective branch membership. No default role assignments were added.
- [Routes](../../routes/payment-methods.php) expose GET and POST /platform/payment-methods, PUT /platform/payment-methods/{code}, PATCH /platform/payment-methods/{code}/archive and /restore. GET /clinics/{clinic}/branches/{branch}/payment-methods returns only active codes and English names for the authorized branch. The management list supports q, status, sort, direction and page. The React screen belongs to Step 5.
- [Form request](../../app/Http/Requests/Finance/PaymentMethodRequest.php) and [input rules](../../app/Services/Finance/PaymentMethodInput.php) normalize names and codes and reject identity changes, reserved codes, duplicate codes and invalid booleans. [Service](../../app/Services/Finance/PaymentMethodService.php) verifies grants independently, signs events and changed values in the same transaction, skips unchanged updates and restores inactive. A patient_payments reference, including archived history, or a missing expected payment_method column blocks archive. No patient_payments table was added.
- [Tests](../../tests/Feature/PaymentMethodAccessTest.php) run with the schema tests on in-memory SQLite. The 12 tests passed with 164 assertions, covering allowed and denied writes, signed changes, no-op updates, rollback, protected codes, retention, membership revocation, scoping and listing. The broader finance, permission catalog and migration discovery run passed 36 tests with 742 assertions, including the payment method suite.
- No deployment, database migration, permission sync on the development database or role grants were performed. Use the existing permission catalog synchronization process before assigning grants.

## 5. Screen evidence — 21 December 2026

- [React screen](../../resources/js/pages/payment-methods/index.tsx) uses the existing URLs. Master Data opens the platform list. The branch sidebar selects an authorized branch, preferring the current one. Branch staff see active methods only. Requests for JSON keep the previous payloads.
- The list searches code and English name, supports sorting and pagination, and offers status filters to platform viewers. Platform actions follow independent grants. Edit preserves the original code. Archive is offered only for inactive, unprotected codes. Archive and restore require confirmation. Dialogs retain invalid input and focus errors. The screen includes loading, empty and translated 403 states.
- English, Dari and Pashto labels use the shared language files. Seed names are localized when unchanged. Custom English names remain visible.
- In-memory SQLite passed 13 payment-method tests with 225 assertions, including Inertia access, branch filtering, redirect and JSON tests. The payment method and sidebar frontend suites passed 19 tests. TypeScript, scoped PHPStan and shared-file diff checks passed.
- A headless Edge fixture rendered the React screen and project CSS at 360 × 568 and 1280 × 800 in English LTR, Dari RTL and Pashto RTL. All six checks passed for heading, direction, width, dialog fit, retained invalid input, error focus and Escape. The fixture simulated a failed submission. See Step 6 for the authenticated run.
- No development database migration, seed, permission sync or role assignments were performed. Final owner acceptance is recorded in Step 7.

## 6. Testing and acceptance verification — 21 December 2026

**Finding and correction.** On the first authenticated visit without query parameters Laravel serialized empty filters as an array. React tried to call the array sort function during state initialization and rendered a blank page. The controller now supplies explicit default filters. The Inertia test checks the default sort, direction and status.

**Authenticated Edge run.** A temporary build and SQLite database ran the Laravel application on loopback. Synthetic users signed in through the login screen. English desktop (1280 × 840), Dari and Pashto mobile (375 × 720) passed duplicate rejection with input retention, creation, name update, deactivation, reload, archive and inactive restoration. An ungranted user saw the 403 page. No development data or deployed assets changed.

**Audit evidence.** Each locale created a distinct method, changed Demo voucher to Updated voucher and changed active from 1 to 0. The database retained all three updated records as inactive after restore. The application verified signatures on 12 web events and 21 field changes, including actor IDs and archive/restore timestamps. The automated tests also check separate creator and editor grants, exact before/after values and transaction rollback if recording a later update field fails.

**Final runs.** PaymentMethodAccessTest and PaymentMethodSchemaTest passed 15 tests with 252 assertions. The broader run including financial account access and schema, permission catalog and migration discovery passed 39 tests with 830 assertions, inclusive of those 15. Payment method and sidebar Vitest suites passed 19 tests. PHPStan and Pint passed on the changed controller and test.

## 7. Final review — 21 December 2026

Reviewed the 082 migration, model, factory, seed integration, permissions, policy, validation, transactional service, signed audit records, controller, routes, navigation, translations, React page and test coverage. No blocking issue was found within the approved SQLite scope. Changes remain in the working tree. Shared files also contain earlier work, and the staged P02 migration moves are outside this review.

| Check | Evidence |
| --- | --- |
| Backend regression | 39 passed, 830 assertions across payment methods, financial accounts, permission catalog and migration discovery |
| Frontend regression | 19 passed across payment methods and sidebar |
| Static checks | PHPStan reported zero errors and Pint passed on the 12 dedicated PHP files. TypeScript exited successfully. Shared-file diff whitespace check passed. |
| Localization | All 47 checked labels were present in each of fa-AF and ps-AF. Step 6 records the authenticated browser and audit verification. |
| 21 Exports | N/A for the approved scope. The requested catalog supports listing, search and pagination. No export was requested or implemented. |

The migration is SQLite-only. Verification used disposable databases and a temporary browser build. No development migration, permission synchronization, live grant assignment, deployment or commit was performed. The future patient payments integration remains outside 082. No work on 083 invoices has started.

**Owner sign-off recorded** — “Approved 082 — Close” on 21 December 2026. Checkpoint 24 is complete. Exports remain N/A for the reason above.

## Micro-checkpoint tracker

Only accepted checkpoints are marked. The owner accepted automated and acceptance testing in Step 6. The export disposition is documented above.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Evidence / blocker — Step 7 evidence recorded. No outstanding closure blockers.

Owner / date — final written approval received on 21 December 2026. Closed with 23 accepted checkpoints and 1 N/A.

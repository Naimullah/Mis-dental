# Table 167 · laboratory_payments

R2.4 · S07 Dental laboratory lifecycle · Working days 297–300 · 30 December 2026

**Closed on 30 December 2026.** The project owner accepted the build and closed table 167.

The owner previously wrote “Approve table 167 as recommended.” This covered the eleven fields, payment workflow, expense recognition at posting and related controls.

## Original inspection before implementation

- No dedicated migration, model, factory, seeder, policy, form request, controller, route, service, React page, permission definitions or tests were found for laboratory payments. Read-only inspection of the new application's database/database.sqlite found no laboratory_payments table and no corresponding permission codes. All five parents, journal_entry_lines and laboratory_invoice_items exist. The three composite parents have unique (clinic_id, id) keys.
- The [invoice migration](../../database/migrations/laboratory/2026_12_29_100000_create_laboratory_invoices_table.php) and [enum](../../app/Enums/LaboratoryInvoiceStatus.php) reserve partly_paid and paid for payments. The current update guard prevents entering those states. [Approval](../../app/Services/Laboratory/LaboratoryInvoices.php) checks lines and records an audit, with no invoice journal. The invoice is clinic-wide and has no branch or legal entity column.
- [Expense payments](../../app/Services/Finance/ExpensePayments.php) provide a pattern for installments and decimal rounding. [Account balance rebuilds](../../app/Services/Finance/AccountBalanceService.php) and [account archive checks](../../app/Services/Finance/FinancialAccountService.php) omit laboratory payments. [Journal entries](../../app/Services/Finance/JournalEntries.php) support balanced posting, open periods, separation of duties and a linked reversal. Creation currently uses a manual source. No automatic laboratory posting account mapping was found.
- **Legacy.** Searches of D:\dental\dentalMIS source, routes, migrations, SQL, documentation and reference files found no matching payment table. Both local SQLite schemas were inspected read-only. Neither database/database.sqlite nor database/p03_dev.sqlite has a laboratory payment table or matching payment fields. The configured legacy PostgreSQL database was not queried. No table fields can be listed from the available sources.
- The separate D:\dental\laboratory-report.xlsx header describes order code, laboratory, patient, doctor, teeth, work type, dispatch, delivery, cost, amount paid and status. An order-level paid amount cannot establish individual payment numbers, dates, currency, account or journal links. No backfill is proposed.

## Dependency evidence

| Parent | Recorded acceptance |
| --- | --- |
| clinics | [Signed off 5 December](../../P05-module-review.md#L345) |
| currencies | [SQLite accepted 7 December](currencies-locales-sqlite-acceptance-2026-12-07.md). PostgreSQL deferred. |
| financial_accounts | [Closed 21 December](financial-accounts-081-step1-inspection-2026-12-20.md). SQLite only with a PostgreSQL waiver. |
| journal_entries | [Draft scope closed 27 December](journal-entries-137-step1-inspection-2026-12-26.md#L135). [Table 143](journal-entry-lines-143-step1-inspection-2026-12-27.md#L249) accepted posting, reversal and isolated PostgreSQL rules on 29 December. |
| laboratory_invoices | [Closed 29 December](laboratory-invoices-151-step1-inspection-2026-12-29.md#L7). [Invoice items](laboratory-invoice-items-153-step1-inspection-2026-12-29.md#L74) also closed. |

All five have evidence for the requested SQLite scope. Full PostgreSQL migration support remains unverified.

## Definitions for approval

The v5.1 Development Tracker row 168 identifies step 167. The v5.1 data dictionary uses the older queue number 183 for S07.10. Columns rows 1186–1195 agree with the ten proposed fields. Review additions row 15 lists the required retry key. Use these definitions over the older v5 catalog, which differs on number length, amount precision, paid_at nullability and status length.

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | clinics.id from authenticated context |
| laboratory_invoice_id | BIGINT | Yes | Same-clinic laboratory_invoices.id |
| financial_account_id | BIGINT | Yes | Same-clinic financial_accounts.id |
| payment_no | VARCHAR(40) | Yes | Normalized, nonblank, unique within clinic |
| amount | NUMERIC(19,4) | Yes | Positive after currency rounding |
| currency_code | CHAR(3) | Yes | currencies.code from invoice, must match account |
| paid_at | TIMESTAMPTZ | Yes | Intended payment time while pending, stored in UTC |
| status | VARCHAR(40) | Yes | CHECK and PHP enum, starts pending |
| journal_entry_id | BIGINT | No | Same-clinic journal_entries.id, null while pending, retained once posted |
| idempotency_key | VARCHAR(80) | Yes | Review addition, immutable, nonblank and unique within clinic |

Add restrictive foreign keys, including clinic_id in the invoice, account and journal references. Index all five requested foreign key columns. Uniquely constrain each non-null journal link within the clinic. Retain the number and retry key after reversal. An authorized retry with the same original request returns the existing result. Reject changed content under the same key. Retain the original request fingerprint in signed audit evidence so pending edits cannot change retry identity.

## Recommended actions and controls

| Action | Allowed change | Effect |
| --- | --- | --- |
| Create | New → pending | Record an intended payment against an approved or partly paid laboratory invoice. No money moves. |
| Edit | Pending → pending | Correct account, amount or payment time. Keep clinic, invoice, currency, number and retry key fixed. |
| Post | Pending → posted | Recheck access, due time, funds and unpaid amount. Deduct once, create one balanced journal and update the invoice atomically. |
| Reverse | Posted → reversed | Require a reason and open-period reversal date. Mirror the journal once, restore the original account and recalculate the invoice. Retain both journals. |

Reject other transitions. Repeated successful actions cannot move money again. No delete, restore, cancellation or generic status edits. Retain protected history, including pending records. A pending record against a fully paid or voided invoice cannot post.

1. **Settlement.** Use laboratory_invoices only. Allow installments up to the unpaid amount. Round half up using the active currency's minor units with exact decimal arithmetic. Reject zero, overflow, lossy storage and currency mismatch. Lock the invoice and affected financial records in one transaction. Recheck the total at posting to prevent concurrent overpayment. Derive approved, partly_paid or paid from posted amounts only. Extend the invoice guard narrowly, preserve approval and line checks, and prevent voiding with posted payments.
2. **Journal decision.** Since invoice approval currently creates no journal, recommend recognizing the paid portion once at posting. Debit the laboratory expense account and credit the paying cash or bank asset account. Require authorized selection of compatible active leaf accounts at posting. Do not guess account codes or create a separate expense or expense payment. If the clinic already accrues laboratory costs elsewhere, resolve that mapping before posting to avoid double counting. Keep a unique journal source event per payment and prevent standalone journal actions from bypassing the payment workflow. Respect period and independent approval controls using the audited payment creator.
3. **Account scope.** Use the selected financial account's legal entity and permitted branch scope. Recheck account visibility, active status, currency and negative-balance rules. Include posted laboratory payments once in balance rebuilds and prevent archiving referenced accounts.
4. **Access and audit.** Default deny clinic.laboratory_payments.view, create, update, post and reverse. Require invoice visibility and applicable account and journal authority. Scope every query and action to the authenticated clinic. Audit each change in the same transaction. No automatic grants.
5. **Additive build.** Add migration, model, factory, opt-in demo seeder, validation, policy, service, routes and controller. Add an invoice-linked React workflow with named actions, search, filters, sorting, pagination, paid and outstanding totals, validation, loading, empty and denied states. Verify English, Dari and Pashto including RTL.
6. **Verification.** Test in-memory SQLite migration and rollback, composite keys, cross-clinic and unauthorized access, audited edits, number and key conflicts, retries, currency rounding, partial and full payment, overpayment, invalid moves, journal balance, reversal, account rebuild, rollback on failure and immutable history. Check the React workflow and browser layouts. Review the diff before requesting final acceptance.

## Approved scope

The recorded approval covers the ten definitions, required idempotency_key, unique keys, three states and actions, installment limits, recognition at payment, journal controls and linked invoice and balance changes above. It excludes persistent rollout, permission sync and grants.

## Implementation evidence | 30 December 2026

The original inspection above predates the partial build found on resuming work. The workspace already contained the migration, model, factory, enum, request, policy, permissions, service, audit and finance integration. The remaining work added the opt-in seeder, controller, routes, invoice link, payment page, translations and tests. The final review also tightened reversal retries and model protection.

- Rechecked the five linked acceptance records and the legacy source and both SQLite schemas. No matching legacy table or field list was found. The local legacy PostgreSQL server refused the read-only metadata connection. No legacy data was imported.
- [Schema](../../database/migrations/laboratory/2026_12_30_160000_create_laboratory_payments_table.php) and [payment service](../../app/Services/Laboratory/LaboratoryPayments.php) implement the approved eleven fields, clinic constraints, signed creation evidence, invoice totals and protected history. An exact retry is safe. A reversal with a different date or reason is refused.
- [Routes](../../routes/laboratory-invoices.php) are under each invoice. The [screen](../../resources/js/pages/clinic/laboratory-payments/index.tsx) displays the whole invoice balance and only the rows visible to the user. Existing clinic-wide invoice access requires clinic administrator membership. Payment and finance permissions must also be present for the relevant branch. No roles received new permissions.
- [Demo seeder](../../database/seeders/Laboratory/LaboratoryPaymentSeeder.php) runs only in local or testing environments. It uses the approved DEMO-INV for DEMO-LAB and CASH-AFN. Its approver must have payment creation access. It only prepares a pending payment.
- Reviewed the payment files and the invoice, journal, balance, account archive, route and permission changes. The scoped Git whitespace check passed. Existing unrelated changes, including the missing lang/en.json, were left in place. English uses the source labels.

### Verification

| Check | Result |
| --- | --- |
| [Payment features](../../tests/Feature/LaboratoryPaymentTest.php) on in-memory SQLite | 9 tests passed, 179 assertions. Includes empty rollback and reapply, populated rollback refusal, currency rounding, insufficient funds, stale installments, retry conflicts, audit, access, journal rollback, reversal, balance rebuild and history. |
| Invoice and invoice item, journal and journal line, account balance, financial account access and schema suites | 70 tests passed, 1,428 assertions |
| [Payment component](../../tests/frontend/laboratory-payments.test.tsx) and invoice component | 11 tests passed, including validation, loading, empty results and both RTL locales |
| Chrome with synthetic props, real page and stylesheet, mocked Inertia and locale selection | 18 checks passed for list, create and post at 390 and 1280 pixels in English, Dari and Pashto. Verified direction and horizontal containment. |
| Static checks | Application TypeScript, focused PHPStan and PHP formatting passed. |

### Final owner sign-off | 30 December 2026

The project owner wrote “Accept build and close table 167” in chat after reviewing the reported results. Acceptance covers the SQLite build and the verification recorded above. Browser checks used fixtures. A signed-in end-to-end browser session, native-language review and the full PostgreSQL migration chain remain unverified. The local legacy PostgreSQL server refused the read-only connection.

No persistent migration, permission sync, role grants or commit were performed. Work stopped at table 167.

## Micro-checkpoints

- [x] 01 Inspect
- [x] 02 Approve schema
- [x] 03 Migration
- [x] 04 Model
- [x] 05 DB integrity
- [x] 06 Validation
- [x] 07 Service
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP
- [x] 11 Listing
- [x] 12 Search
- [x] 13 Sorting
- [x] 14 Filtering
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- 19 Delete / restore · N/A because the lifecycle protects all records.
- [x] 20 Localization
- 21 Exports · N/A because the requested workflow excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

The project owner accepted all 22 applicable checkpoints on 30 December 2026. Checkpoints 19 and 21 are N/A for the reasons recorded above.

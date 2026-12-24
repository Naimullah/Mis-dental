# 087 payment_allocations | Owner review | 21 December 2026

R1.7 | S09 Patient billing, receipts & refunds | Protected | Closed by owner sign-off on 22 December 2026.

## Inspection

- The initial inspection preceded implementation. The 22 December recheck found the [migration](../../database/migrations/finance/2026_12_21_160000_create_payment_allocations_table.php), [model](../../app/Models/Finance/PaymentAllocation.php), [routes](../../routes/payment-allocations.php), [service](../../app/Services/Finance/PaymentAllocationService.php) and [React page](../../resources/js/pages/clinic/payment-allocations/index.tsx).
- No equivalent found in the legacy source or migrations under `D:\dental\dentalMIS`. Read-only SQLite catalog searches covered `database/database.sqlite` (11 tables) and `database/p03_dev.sqlite` (47 tables). Neither contained a matching table or field definition. Legacy fields to map: none identified. The legacy RbacSeeder lists payment permissions only for receipt and reversal.
- Both [payments](../../database/migrations/finance/2026_12_21_150000_create_patient_payments_table.php) and [invoices](../../database/migrations/finance/2026_12_21_120000_create_invoices_table.php) already have unique (clinic_id, id) keys. Currencies uses code as its primary key and minor_units for precision.

| Prerequisite | Written evidence |
| --- | --- |
| clinics | [SQLite sign-off recorded](Dental-MIS-v5.1-CRUD-inspection.md#L479). Full acceptance unverified. |
| currencies | [SQLite accepted 7 December](currencies-locales-sqlite-acceptance-2026-12-07.md). PostgreSQL deferred. |
| invoices | [083 closed 21 December](invoices-083-step1-inspection-2026-12-21.md). The concurrency waiver applies to 083 only. |
| patient_payments | [086 accepted through Step 3](patient-payments-086-step1-inspection-2026-12-21.md) on 22 December. Checkpoints 01–05 accepted. 086 remains open. |

## Approved additive design

All seven columns are required. No extra lifecycle or timestamp columns.

| Column | Type | Rule |
| --- | --- | --- |
| id | BIGINT identity | Primary key |
| clinic_id | BIGINT | References clinics.id, taken from authenticated clinic context |
| payment_id | BIGINT | (clinic_id, payment_id) references patient_payments(clinic_id, id) |
| invoice_id | BIGINT | (clinic_id, invoice_id) references invoices(clinic_id, id) |
| applied_amount | NUMERIC(19,4) | Positive after currency rounding |
| currency_code | CHAR(3) | References currencies.code and matches both parents |
| applied_at | TIMESTAMPTZ | Application time set by the server |

- Index clinic_id, payment_id, invoice_id and currency_code. Use restrictive foreign keys. Add a model, factory and opt-in sample seeder.
- Propose a posted payment and an issued or partly paid invoice for the same clinic, branch, patient and currency. Allow an authorized correction on a paid invoice. Lock the payment then the invoice inside one transaction. Recalculate both allocated totals excluding the row being corrected. Reject any excess over payment amount or invoice grand_total_snapshot. Use exact decimal arithmetic and currency minor units.
- Propose amount-only corrections with a required reason and protected before/after audit history. Preserve identity, parent links, currency and applied_at. Recalculate invoice payment status and record transitions in invoice_events. Block reversal or void while allocations remain. A full release or reassignment needs a separate approved reversal design. No routine delete, restore or soft delete. No account balance changes.
- Add default-deny view, create and update permissions for authorized Staff and Clinical users, policy, form requests, clinic-scoped service, routes and transactional audits. Add a React list and form with search, sorting, filters, pagination, validation, loading, empty and denied states, English, Dari and Pashto, and RTL checks.
- Verify in-memory SQLite, audit rollback, clinic isolation, currency rounding, both balance limits, protected history and UI states. Race separate writes against both limits on an approved disposable PostgreSQL database. Check parent schema compatibility first. Keep 087 open until both races pass and the owner signs off.

## PostgreSQL scope

The invoice and patient payment migrations support SQLite only. The owner approved a test-only parent schema with equivalent parent keys, money types and status rules, then separately approved a temporary local cluster for 087 on 22 December. The races exercise the real allocation migration, policy, service and audit logic. Full PostgreSQL replay of parent migrations remains outside this evidence.

## Implementation and verification | 21 December 2026

The [migration](../../database/migrations/finance/2026_12_21_160000_create_payment_allocations_table.php) adds the seven columns, four indexes, tenant foreign keys and database guards. The [service](../../app/Services/Finance/PaymentAllocationService.php) uses payment then invoice locks, currency half-up rounding, decimal totals, invoice events and signed audit changes. A correction updates only the amount and requires a reason. The reason and before/after amounts are kept in signed audit changes. Allocation does not move cash. Payment reversal and invoice void check for allocations under the existing parent locks. Full release and reassignment remain outside this approval.

The [screen](../../resources/js/pages/clinic/payment-allocations/index.tsx) is under Finance at `/clinics/{clinic}/branches/{branch}/payment-allocations`. Active branch members need `clinic.payment_allocations.view` plus the corresponding `.create` or `.update` permission to write. No role was granted access automatically. The history shows 20 entries per page. Receipt and invoice lookups return up to 30 matches each. The opt-in DemoPaymentAllocationSeeder uses a posted DEMO-087 receipt with an authorized collector and a matching issued DEMO-087 invoice in a demo clinic. It applies one currency unit through the service. No persistent database was migrated or seeded.

| Evidence | Result |
| --- | --- |
| [PaymentAllocationAccessTest](../../tests/Feature/PaymentAllocationAccessTest.php) with in-memory SQLite | 7 passed, 132 assertions. Includes schema and indexes, audit signatures and rollback, parent history, cross-clinic attempts, default denial, amount correction, 0/2/3 decimal rounding, both caps, pagination, protected rows and repeatable demo data. |
| Combined PHP run including the allocation tests, payments, invoices, invoice items, financial accounts, payment methods, permissions and migration discovery | 74 passed, 1,601 assertions, 2 PostgreSQL races skipped. |
| [Frontend tests](../../tests/frontend/payment-allocations.test.tsx) plus payments, invoices and sidebar | 28 passed across 4 files. English, Dari and Pashto submissions, correction, loading, errors, empty state, pagination and RTL direction checked in happy-dom. Live browser layout and native translation review remain unverified. |
| Review and static checks | Reviewed allocation files, route registration, parent guards, navigation, permissions and translations. TypeScript no-emit, Pint on new PHP files and git diff --check passed. Checked new files for whitespace and conflict markers. Existing unrelated changes retained. |

## Verification on 22 December 2026

- Rechecked the legacy application, migrations and both SQLite catalogs read-only. No matching table or fields were found. Reviewed the allocation files, finance routes, access-denied handling, permission checks, sidebar entry, parent guards, audit history, [factory](../../database/factories/Finance/PaymentAllocationFactory.php) and [opt-in seeder](../../database/seeders/Finance/DemoPaymentAllocationSeeder.php).
- **106 tests, 2,225 assertions passed** on in-memory SQLite across allocations, payments, invoices, invoice items, financial accounts, payment methods, permissions, translations and migration discovery. These include corrections from paid to partly paid, audit rollback, default denial, cross-clinic attempts, currency rounding, both caps and retained history.
- **2 tests, 16 assertions passed** in [PaymentAllocationConcurrencyTest](../../tests/Feature/PaymentAllocationConcurrencyTest.php) on disposable PostgreSQL 16.16, bound to loopback. One race shared a payment across invoices. The other shared an invoice across payments. Each second writer waited on the first, then received the balance validation error when a second 7 would have exceeded 10. Only one allocation of 7.0000, one invoice event and one audit log remained in each case. The schemas were dropped, the server stopped and the temporary directory removed.
- **29 tests passed** across the allocation, payment, invoice and sidebar frontend suites. Headless Edge used the actual allocation component, styles and translations with synthetic records, blocked network requests and simulated Inertia submissions. English, Dari and Pashto passed direction, horizontal overflow, creation, correction and pagination checks. Layout checks covered 390 and 1280 pixels. Native translation review remains unverified.
- Pint passed on all 11 allocation PHP files. `git diff --check` passed and all local links in this review resolved. No persistent database migration, role assignment or deployment was performed. No work on 088.

## Checkpoint 23 walkthrough | 22 December 2026

The [billing walkthrough](../../tests/Feature/PaymentAllocationAccessTest.php) uses synthetic data and in-memory SQLite. It sends HTTP requests through the application and checks the Inertia page data after each change.

| Action | Observed result |
| --- | --- |
| Select a posted receipt of 12 AFN and an issued invoice of 10 AFN | Both balances visible, no allocations |
| Apply 10 AFN | Invoice paid and removed from available choices, 2 AFN left on the receipt |
| Try correcting the allocation to 10.01 AFN | Validation error, allocation stays at 10 and only the original allocation audit exists |
| Correct to 8 AFN with a reason | Invoice returns to partly paid with 2 due, receipt has 4 available, one allocation remains with two audit entries and the reason recorded |
| Open the result with view permission only | Amount visible, no writable choices, update returns 403 and amount stays at 8 |

The allocation suite passed 8 tests with 201 assertions. The broader SQLite run including that suite passed 110 tests with 2,369 assertions. The four frontend suites passed 29 tests. Pint on the changed test and `git diff --check` passed. This follow-up changed the test and review only. The PostgreSQL and Edge evidence above comes from the earlier runs. No new cluster was created.

## Tracker

On 21 December 2026 the owner accepted inspection, the seven columns and the recommended rules. The owner kept 086 open, accepted the two N/A reasons and initially approved only the PostgreSQL test approach.

On 22 December 2026 the owner approved the disposable local 087 cluster. After reviewing the results the owner replied **“Accept 03–18, 20 and 22, keep 23–24 open”**.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | N/A 19 Delete / restore (protected history) | [x] 20 Localization

N/A 21 Exports (outside scope) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

On 22 December 2026 the owner reviewed the HTTP walkthrough results and replied **“Accept 23 and sign off 24, closing 087 with 086 still open”**. All 22 applicable checkpoints are accepted. Checkpoints 19 and 21 have approved N/A reasons. Both required PostgreSQL races passed with test-only parents. This decision closes 087 only. 086 remains open and 088 was not started.

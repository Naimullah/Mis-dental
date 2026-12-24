# 088 account_balances | Owner review | 22 December 2026

R1.7 | S09 Patient billing, receipts & refunds | Protected | Closed by owner on 22 December 2026

## Inspection and approval

- [081 financial_accounts](financial-accounts-081-step1-inspection-2026-12-20.md#L181) was closed by the owner on 21 December with a PostgreSQL waiver. It has a unique (clinic_id, id) key and holds account settings, including allow_negative, but no amount.
- [086 patient_payments](patient-payments-086-step1-inspection-2026-12-21.md#L84) already included this table with owner approval. The [migration](../../database/migrations/finance/2026_12_21_150000_create_patient_payments_table.php#L14) defines clinic_id, financial_account_id, balance and updated_at with a composite primary key and a composite account foreign key. Posting and reversal already change balances in the payment transaction. The account archive guard checks for references. The local development SQLite catalog (126 tables) did not contain the finance tables at inspection. No persistent migration was run.
- Legacy search in D:\dental\dentalMIS covered source, migrations, SQL and read-only SQLite catalogs database/database.sqlite (11 tables) and database/p03_dev.sqlite (47 tables). No equivalent table or field was found. There are no legacy fields to map.
- No direct balance page, controller or API was found. The allocation screen refers to outstanding invoice amounts. No journal source exists yet.
- [The existing payment test](../../tests/Feature/PatientPaymentAccessTest.php#L171) preserves an opening 3.71 outside payment history. A payment-only rebuild cannot infer that opening amount.

The owner replied on 22 December 2026, “Approve 01–02 as proposed, including guarded rebuilds. Proceed with implementation and tests.”

Approved work includes a follow-up SQLite migration retaining all rows, a direct clinic foreign key, protected keys and deletion, a read-only model, factory, demo seed, one transactional balance service and tests. A rebuild sums posted payments for the clinic and account, skips pending and reversed payments, creates missing rows, leaves matching rows unchanged and flags discrepancies for explicit correction. No user routes or UI.

## Implementation and review | 22 December 2026

- [Migration](../../database/migrations/finance/2026_12_22_180000_protect_account_balances_table.php) upgrades the table created by 086 in one SQLite transaction. It retains all four values, adds the direct clinic reference, keeps the composite account reference and primary key, validates timestamps, and rejects deletion, replacement and key changes. Rollback refuses populated balances. The 086 migration is unchanged.
- [AccountBalance](../../app/Models/Finance/AccountBalance.php) exposes a decimal with four places and an immutable timestamp. Instance saves, deletes and numeric adjustments are blocked. [The factory](../../database/factories/Finance/AccountBalanceFactory.php) makes unsaved snapshots. [DemoAccountBalanceSeeder](../../database/seeders/Finance/DemoAccountBalanceSeeder.php) runs after the demo payment in DemoDataSeeder and uses the service only in local or testing environments. The demo payment starts pending, so a new demo account starts at zero.
- [PatientPaymentService](../../app/Services/Finance/PatientPaymentService.php) keeps the existing branch permissions, validation and signed audit transaction. [AccountBalanceService](../../app/Services/Finance/AccountBalanceService.php) saves the transition and applies its delta once. A repeated transition does nothing and a stale post after reversal is rejected. No new role grants.
- The internal rebuild(clinicId, accountId) validates account ownership, sums only posted payments using decimal arithmetic and rejects totals that lose precision in SQLite. An absent row is inserted with a signed audit event. A matching row keeps its timestamp. A mismatch raises DomainException and preserves the row for owner review. An opening amount absent from the source records cannot be recovered if the snapshot is missing.
- Reviewed the changed payment service against the pre-task file, the two seeder registration lines and the new files. The existing financial account archive check already includes this table. No direct reference in routes, HTTP handlers, React pages or config. No public balance endpoint or correction action was added. The service-only write restriction is enforced by application design. A privileged raw SQL writer can still set a valid amount.

## Verification

- [AccountBalanceTest](../../tests/Feature/AccountBalanceTest.php) passed independently on in-memory SQLite, 10 tests and 74 assertions. Covers populated migration, rollback refusal, protected rows, same-account totals, missing snapshot recovery, idempotency, stale replay, mismatch preservation, tenant isolation, precision rejection, audit rollback, seed replay and route absence.
- Combined in-memory SQLite run passed, 115 tests and 2,212 assertions including the 10 above. Suites covered financial accounts, payment methods, invoices and items, patient payments, allocation access, balances and migration section discovery. Existing payment tests include authorization, opening amounts and rollback on payment audit failure.
- Acceptance examples passed. Posted 0.1001 and 0.2002 rebuilt to 0.3003 despite pending, reversed and other-account payments. Replaying a 0.20 post and reversal left 0.0000. A stored 13.71 against 10.00 in posted payments remained 13.71 and raised a discrepancy.
- PHPStan passed on all eight touched PHP files. Pint passed on the seven files specific to the balance and payment changes. The shared demo registry passed PHP syntax and Git whitespace checks.
- Scope was SQLite only. No PostgreSQL test, persistent deployment, production seed or unrelated full-project suite was run.

## Checkpoints

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP (absence tested) | N/A 11 Listing | N/A 12 Search

N/A 13 Sorting | N/A 14 Filtering | N/A 15 Pagination | N/A 16 React UI

[x] 17 Create (service only) | [x] 18 Update (service only) | N/A 19 Delete / restore | N/A 20 Localization

N/A 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

The owner accepted these N/A reasons. The table has no user-facing collection or screen, so 11–16 do not apply. Protected rows cannot be deleted or restored (19). There are no new user-facing strings (20) or export surfaces (21).

## Owner sign-off | 22 December 2026

The owner wrote “Accept the evidence and N/A reasons, approve checkpoints 03–24 and close 088. Stop before 089.”

Table 088 is closed with 15 accepted checkpoints and 9 accepted N/A reasons. Table 089 country_locales was not started.

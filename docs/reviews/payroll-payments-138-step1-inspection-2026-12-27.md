# Table 138 `payroll_payments` | Step 1 inspection and approval request | 27 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size L (working days 232–235) | **Protected** | **Closed by the owner on 27 December 2026 (SQLite), with work carried forward.**

## Inspection

- **New app:** nothing is built for `payroll_payments`: no migration, model, service, route, page, permission or test. The card says "reported partly done"; the related code is the payroll "Mark paid" action (`Payrolls::pay`), which moves no money and says table 138 takes it over, and the archive check in `FinancialAccountService`.
- **Legacy (`D:\dental\dentalMIS`):** no payroll or payroll payment table was found; only permission codes and translations.
- **Documents:** the data dictionary (S10.08) lists the 10 columns, all Proposed, plus `idempotency_key` as a review addition. Rule: "Pay once, allocate branches via `payroll_branch_allocations`". The tracker says "Not started".
- **Development database (read-only):** no `payroll_payments` table; 0 payrolls, financial account balances, patient payments and accounting periods.

## Dependencies

| Table | Record |
| --- | --- |
| `clinics` | Owner sign-off, 5 December |
| `currencies` | SQLite acceptance, 7 December |
| `financial_accounts` (081) | Closed, SQLite only |
| `payrolls` (133) | Closed 26 December, SQLite only |
| `journal_entries` (137) | Closed 27 December with posting **not built** (table 143) |

## What the inspection changes

1. **No journal can be posted yet.** `journal_entry_id` is optional in the dictionary, and patient payments already post without one.
2. **Account balances come only from patient payments.** `AccountBalanceService` must also subtract posted payroll payments, including in its rebuild check.
3. **A payroll cannot go from paid back to approved, and a paid commission cannot go back.** Reversing a payment needs both guards widened.
4. **Existing gap:** reversing a paid payroll today leaves its commission entries `paid`, so they are never picked up again.

## Proposed columns

The 10 dictionary columns and `idempotency_key`, with no others. Who did what, and reversal reasons, stay in the signed audit log.

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | `clinics` |
| `payroll_id` | BIGINT | Yes | Same clinic |
| `financial_account_id` | BIGINT | Yes | Same clinic; active; payroll period's legal entity; same currency |
| `payment_no` | VARCHAR(40) | Yes | Generated `PP-000001`; unique within clinic |
| `amount` | NUMERIC(19,4) | Yes | The payroll's net, copied and never typed; above zero |
| `currency_code` | CHAR(3) | Yes | The payroll's currency |
| `status` | VARCHAR(40) | Yes | `pending`, `posted`, `reversed`; CHECK and PHP enum |
| `paid_at` | TIMESTAMPTZ | Yes | When the money was or will be paid; not in the future at posting |
| `journal_entry_id` | BIGINT | No | Same clinic; stays empty until table 143 |
| `idempotency_key` | VARCHAR(80) | Yes | Unique within clinic; a repeated submit creates nothing |

No `deleted_at`; rows are never deleted. One payment that is not reversed per payroll, so no part payments.

## States

| Move | Effect |
| --- | --- |
| create → `pending` | Only for an `approved` payroll. Nothing moves |
| `pending` → `pending` | Account and date may change |
| `pending` → `reversed` | Cancel, with a reason. Nothing moves |
| `pending` → `posted` | In one transaction: account balance goes down, payroll becomes `paid`, its commissions become `paid` (the accounting period rule stays) |
| `posted` → `reversed` | With a reason and reference, in one transaction: balance goes back, payroll returns to `approved`, its commissions return to `approved` |

`reversed` is final. Posting is refused if the balance would go below zero and the account does not allow negative balances.

Changes to existing behaviour:

- The payroll **Mark paid** button is removed; posting a payment replaces it.
- A payroll with a posted or pending payment cannot be reversed until the payment is reversed or cancelled.
- The `payrolls` and `doctor_commission_entries` database guards are replaced to allow `paid` → `approved`, only when the payroll's payment is `reversed`.

## Access and screen

- Permissions `clinic.payroll_payments.view`, `.create`, `.update`, `.post`, `.reverse`; default deny, Critical, no role grants; clinic administrators only, as for payrolls.
- One React page: list, search by payment number or employee, filters (period, account, state), sorting, pagination, create and edit form, one button per allowed action; English, Dari, Pashto, right to left; validation, loading, empty and access-denied states.

## Checks

The card's tests (audited create and update, other clinic refused, duplicate number, invalid move, rounding, isolation), plus: repeated submit, balance down and back, negative balance refused, payroll and commission moves, database guards. SQLite; PostgreSQL gets constraints only.

## Not covered by this approval

A development database write, a role grant, a commit or a push.

## Questions for approval

1. Approve the 11 columns and states? (Recommended: yes.)
2. **Post now, without journal entries** (recommended), or keep payments `pending` until table 143? Posting now means table 143 must create the entries for payments already posted.
3. Should reversing a payment return the payroll and its commissions to `approved` (recommended)?
4. Full net only, no part payments? (Recommended: yes.)
5. The gap in point 4 above: leave it as a separate follow-up (recommended), or fix it in this table?

## Approval | 27 December 2026

The owner replied **"Approve as recommended"**: the 11 columns and states; post now without journal entries; reversal returns payroll and commissions to `approved`; full net only; the commission gap left as a follow-up.

## Implementation | 27 December 2026

- **Built:** migration `database/migrations/finance/2026_12_27_050000_create_payroll_payments_table.php`; `PayrollPaymentStatus`, model, factory and seeder (opt-in pending demo payments, local/testing SQLite); policy, request, `PayrollPayments` service, controller, `routes/payroll-payments.php`; five permissions; page `clinic/payroll-payments` and sidebar link; Dari and Pashto strings (machine drafted, need native review).
- **Changed in existing tables' code:** `AccountBalanceService` (signed adjustment; rebuild subtracts posted salary payments); `PayrollCommissions` (return to `approved`); the payroll `pay` action, route and button are removed; a payroll with a live payment cannot be reversed. The migration replaces the `payrolls_moves` and `commission_workflow` triggers and its `down()` restores them.
- **Stricter than proposed:** creating, changing, posting and reversing also need `clinic.payrolls.view_sensitive`, and without it amounts are hidden, because an amount is a net salary.
- **Left in place:** permission `clinic.payrolls.pay` is now unused.
- **Commission gap:** it no longer arises for payrolls paid through a payment, because the payment must be reversed first and that returns the commissions. No separate follow-up is needed unless a payroll was marked paid before this table (the development database has none).
- **PostgreSQL:** constraints only. Its existing commission guard would refuse reversing a payment that carries commissions.

## Checks

- `PayrollPaymentTest` and the updated `PayrollTest` and `DoctorCommissionEntryTest` pass. Frontend: 636 passed, 1 failed (the known identity document types "Translations" test).
- Full server suite: 2010 tests, 2005 passed, 4 skipped, 1 failed (`ClinicAccessAcceptanceTest`, run while the frontend was being rebuilt); that file then passed on its own, 7 of 7.
- Pint and PHPStan passed on the changed PHP files checked; `bootstrap/app.php` and `HandleInertiaRequests.php` not checked. `tsc` and `npm run build` passed.
- Browser, on a throwaway copy of the database: create and post a payment, balance and payroll updated, Dari right to left, no console errors. Edit, cancel and reverse were checked by tests only. The server and copy were removed.

## Development database

Not written. The migration and permission sync are pending the owner's word.

## Acceptance

The owner replied **"Accept build"**. This does not cover a development database write, role grant or commit.

## Development database write | 27 December 2026

The owner asked to back up and apply.

- Backup: `database/backups/database-before-138-payroll-payments-20261227-084017.sqlite` (integrity ok).
- Ran only `2026_12_27_050000_create_payroll_payments_table.php`. After: integrity ok, foreign key errors 0, 170 tables, `payroll_payments` empty, 11 new triggers and the two widened guards in place, migrations 176, permissions 413 (unchanged), no role grants.
- **Permissions not synced:** the preview would add 18 rows: these 5, 5 journal (table 137), 5 expense (table 139) and 3 expense document (table 140).

## Closure | 27 December 2026

The owner replied **"Close table 138"**. Closed covers the SQLite build above; the items below are not done.

| Carried forward | Where it is done |
| --- | --- |
| `permissions:sync --apply` for the five salary payment permissions; until then the page cannot be used | With tables 139 and 140 |
| Journal entries for posted payments (`journal_entry_id` is empty) | Table 143 |
| PostgreSQL guards and test: not written or run | When a test server exists |
| Edit, cancel and reverse were not checked in the browser (tests only) | Next screen review |
| Native review of the Dari and Pashto text | Language review |

Nothing was committed when this was written.

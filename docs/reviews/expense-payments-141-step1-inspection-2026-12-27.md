# Table 141 `expense_payments` | Inspection and approval request | 27 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size L · 4 days · **Protected** (reversal, never delete)

**Approved for implementation on 27 December 2026.** The owner wrote "Approve as recommended". Development database, permission sync, commit and push are not covered.

## Inspection

- **New app:** no migration, model, route, service or page for this table. It is already named in two places: account archiving (`FinancialAccountService`) and expense void, archive and restore (`Expenses::checkDependencies`).
- **Legacy (`D:\dental\dentalMIS`):** the table 139 search found no expense tables; there are no fields to map.
- **Dependencies:** `clinics`, `currencies`, `financial_accounts`, `journal_entries` (closed) and `expenses` (closed 27 December) exist in the development database.
- **Related code that must change:**
  - `expenses_guard` rejects every move to `partly_paid` or `paid`, and every status move once a journal entry is linked.
  - Void is refused if **any** payment row exists, so a reversed or cancelled payment would block it for good.
  - `AccountBalanceService::rebuild()` counts patient and salary payments only.

## Columns (data dictionary)

| Column | Type | Null | Note |
| --- | --- | --- | --- |
| id | BIGINT identity | No | PK |
| clinic_id | BIGINT | No | FK clinics |
| expense_id | BIGINT | No | Same clinic |
| financial_account_id | BIGINT | No | Same clinic |
| amount | NUMERIC(19,4) | No | Positive, rounded to the currency's minor units |
| currency_code | CHAR(3) | No | Copied from the expense |
| status | VARCHAR(40) | No | pending, posted, reversed |
| paid_at | TIMESTAMPTZ | No | Payment date |
| journal_entry_id | BIGINT | Yes | Same clinic; stays empty until table 143 |
| idempotency_key | VARCHAR(80) | No | Review addition; unique per clinic |

## Proposed rules

1. **Part payments are allowed.** Each payment is above zero and no more than the unpaid balance (expense amount less posted payments). Checked when saved and again when posted.
2. **Only approved or partly paid expenses** can take a payment.
3. **Account:** active, same currency, same legal entity as the expense's branch; an account tied to a branch pays only that branch's expenses.
4. **Actions:** create and edit (pending only: account, date, amount), cancel (pending → reversed, reason), post, reverse (posted → reversed, reason). No delete.
5. **Post** takes the amount from the account balance, respecting `allow_negative`, and sets the expense to `partly_paid` or `paid`. Not before the payment date. **Reverse** returns the money and sets the status back.
6. **The expense status is proven by the database:** triggers allow `partly_paid`/`paid` only when posted payments add up to it, also when a journal entry is linked.
7. **Void** is allowed when an expense has no pending or posted payment.
8. **Access:** `clinic.expense_payments.view`, `create`, `update`, `post`, `reverse` (cancel uses `reverse`), limited to the expense's branch and also needing expense view. Default deny; no role grants. As for salary payments, the same person may create and post if granted both.
9. **Screen:** payments per expense, opened from the expense list, with amount, paid and unpaid totals, search, filters and pagination. English, Dari, Pashto, right to left.
10. **Not included:** journal entries, accounting-period check (table 143), exports, payment numbers or bank references, exchange rates.

## Checks planned

Migration up and down on SQLite; guard tests; part, full, over- and repeated payments; reversal; balance rebuild; another clinic and branch refused; screen tests and a browser check on a copy. PostgreSQL guards written as constraints only, not run. The development database, permission sync, commit and push each need separate approval.

## Build and checks | 27 December 2026

**Built and accepted by the owner ("Accept build", 27 December 2026).** Built as approved. Not committed; the development database is unchanged.

- Migration `2026_12_27_060000_create_expense_payments_table.php`: table, 11 guard triggers, and a wider `expenses_guard` (`down()` restores it).
- Service, policy, request, controller, routes, model, factory, seeder, screen and a "Payments" button on the expense list. Five permissions, no role grants.
- Changed: `ExpensePolicy`, `Expenses` (reversed payments no longer block a void), `AccountBalanceService::rebuild()`, `ExpenseController`, and one `ExpenseTest` section that faked this table.
- Full server suite: 2018 tests, 2014 passed, 4 skipped, 0 failed. Frontend: 641 passed, 1 failed (the earlier identity document types failure). Pint and PHPStan passed on the changed PHP (`bootstrap/app.php` not checked); `tsc` and build passed.
- Browser, on a throwaway copy: added and posted a part payment (totals and status updated), Dari right-to-left layout, expense list button, no console errors. Edit, cancel and reverse were covered by tests only; Pashto was not viewed.

**Carried forward:** PostgreSQL guards (posting is refused there until written); journal entries and accounting-period check (table 143); native review of Dari and Pashto.

## Development database write | 27 December 2026

The owner replied **"Back up and apply"**. Backup: `database/backups/database-before-141-expense-payments-20261227-093437.sqlite` (integrity ok). Migrated and rolled back on a copy, then applied only this migration. After: integrity ok, 0 foreign key errors, `expense_payments` empty with 11 triggers. No permission sync and no role grants.

## Closure | 27 December 2026

The owner replied **"Close table 141"**. **Status: closed (SQLite), with work carried forward.**

| Carried forward | Where it is done |
| --- | --- |
| `permissions:sync --apply` for the five expense payment permissions, and role grants; until then the page cannot be used | With tables 137 to 140 |
| Journal entries and accounting-period check (`journal_entry_id` is empty) | Table 143 |
| PostgreSQL guards: not written; posting is refused there | When a test server exists |
| Edit, cancel and reverse were not tried in the browser; Pashto was not viewed | Next screen review |
| Native review of the Dari and Pashto text | Language review |

Nothing was committed when this was written.

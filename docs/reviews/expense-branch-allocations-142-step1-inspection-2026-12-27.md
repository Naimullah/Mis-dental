# Table 142 `expense_branch_allocations` | Inspection and approval request | 27 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size S · 1 day

**Approved for implementation on 27 December 2026.** The owner wrote "Approve as recommended". Development database, permission sync, commit and push are not covered.

## Inspection

- **New app:** no migration, model, route, service or page. Only `Expenses::checkDependencies` names the table: any row blocks archive and restore of the expense.
- **Legacy (`D:\dental\dentalMIS`):** no expense tables (table 139 search); nothing to map.
- **Dependencies:** `clinics`, `clinic_branches` and `expenses` exist in the development database; `expenses` is closed and has no rows.
- **Pattern to follow:** table 136 `payroll_branch_allocations`.

## Columns (data dictionary)

| Column | Type | Null | Constraint |
| --- | --- | --- | --- |
| id | BIGINT identity | No | PK |
| clinic_id | BIGINT | No | FK clinics |
| expense_id | BIGINT | No | `(clinic_id, expense_id)` to expenses |
| branch_id | BIGINT | No | `(clinic_id, branch_id)` to clinic_branches |
| share_percent | NUMERIC(9,5) | No | Above 0, at most 100 |

One row per expense and branch. Restrictive foreign keys and indexes. No timestamps or soft delete.

## Proposed rules

1. A split is saved or cleared as a whole and must total exactly 100.
2. **Only while the expense is `recorded`** and not archived. Approval, rejection and voiding freeze it. An already approved expense cannot be split.
3. A split is **optional**. An expense with one cannot be approved unless it still totals 100 and every branch is still eligible.
4. **Eligible branches:** active branches of the same legal entity as the expense's branch. The expense's own branch need not be among them. While a split exists, the expense cannot move to a branch of another legal entity.
5. Only percentages are stored. The page shows each branch's amount, rounded to the currency so the parts add up to the expense amount.
6. **A split no longer blocks archive or restore.** It is part of the expense; today's rule would leave a rejected expense with a split unarchivable for good.
7. Changes replace the rows while recorded; old and new percentages are audited.

## Proposed access

- `clinic.expense_branch_allocations.view`, `.create`, `.update`, default deny; no role is granted them. Also needs expense view.
- Branch scoped like the other expense tables: saving or clearing needs the permission at the expense's branch and at every branch in the old and new split. Rows of a branch are shown only with view there.

## Screen and tests

- One page: expenses with their split, search by number or title, filters for branch and state (split, not split), sorting, pagination, and a form for one expense. English, Dari, Pashto, right to left.
- Tests: audited create and update, cross-clinic refusal, isolation, user without the branch denied, the 100 total, rounding, the freeze after approval, database guards. Browser check on a copy.
- Not included: exports, journal entries (table 143 onwards), splitting payments by branch. PostgreSQL gets constraints only.

## For the owner to decide

Approve the five columns and rules 1 to 7. Rule 6 changes a table 139 behaviour. Approval does not cover a development database write, permission sync, commit or push.

## Committed | 27 December 2026

The owner replied **"commit tables 142 and 143"**. The building session left no implementation or browser-check record, and no acceptance or closure by the owner is recorded here.

Checked before committing (in-memory SQLite): expense, journal entry, chart of accounts and payroll payment server tests 92 passed; expense and journal screen tests 43 passed; Pint, PHPStan (table 142 files) and `tsc` passed. Not checked then: the screen in a browser. The migration is not applied to the development database and its permissions are not synced.

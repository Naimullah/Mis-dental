# Table 144 `financial_transfers` | Inspection and approval request | 27 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size L · 4 days · **Protected**

**Status: approved and built; see the sections at the end.**

## Inspection

- **New app:** no migration, model, route, service or page. The only mentions are the archive check in `FinancialAccountService` and its test.
- **Legacy (`D:\dental\dentalMIS`):** no transfer, cash or bank account table found by search; nothing to map.
- **Dependencies:** `clinics`, `currencies`, `financial_accounts` and `journal_entries` exist in the development database. 081 `financial_accounts` is closed; 137 `journal_entries` is closed with work carried forward. `financial_accounts` has no rows.
- **Not built:** 145 `exchange_rates`, so a rate cannot be looked up.

## Two things the sheet does not cover

1. **Account archiving would break.** `FinancialAccountService` treats a dependent table without a `financial_account_id` column as "in use". This table has `from_account_id` and `to_account_id`, so no account could ever be archived. The check has to learn these two columns.
2. **Balance rebuild.** `AccountBalanceService::rebuild` adds up patient, payroll and expense payments. It must include posted transfers, or it will report a false difference.

## Proposed columns

The 13 on the sheet, unchanged in name and type, plus one:

| Added | Type | Why |
| --- | --- | --- |
| idempotency_key | VARCHAR(160), required, unique per clinic | A form sent twice makes one transfer, as for expense and payroll payments |

No `deleted_at` or other timestamps. No row is deleted. Who created, posted, cancelled or reversed, and why, is in the audit log.

## Proposed states

| From | Action | To | Balances |
| --- | --- | --- | --- |
| (new) | create | pending | none |
| pending | edit | pending | none |
| pending | cancel, with reason | reversed | none |
| pending | post | posted | source down, destination up, together |
| posted | reverse, with reason | reversed | both put back, together |

`reversed` is final.

## Proposed rules

1. Two different, active accounts of this clinic and of the **same legal entity**. Each currency is taken from its account.
2. The user enters the amount sent and, when the currencies differ, the amount received. The rate is calculated (received for 1 sent, 10 decimals) and stored. For the same currency the two amounts are equal and the rate is 1.
3. Amounts are above zero and follow the currency's decimals.
4. **Posting** is refused if the source would go negative and does not allow it. A transfer cannot be posted before its date.
5. **Reversing** is refused if the destination no longer holds the money and does not allow a negative balance.
6. The number is assigned as `TR-000001` per clinic.
7. **Journal entry: none yet.** `journal_entry_id` stays empty. Financial accounts are not linked to chart accounts, and one journal entry holds one currency, so a two-currency transfer cannot balance. Payroll and expense payments make no entry either.

## Proposed access

- `clinic.financial_transfers.view`, `.create`, `.update`, `.post`, `.reverse`; default deny, no role granted. The sheet names only view, create and update; post and reverse are separate as for payments.
- The permission is needed for **both** accounts: at the branch of a branch account, and clinic-wide for an account without a branch.
- The creator may post their own transfer, as with payments.

## Screen and tests

- One page with a button per action, search by number, filters for status, account and date, sorting and pagination. English, Dari, Pashto, right to left.
- Tests: audited create and update, cross-clinic refusal, branch denial, duplicate number and repeated form, invalid state moves, rounding, both balances on post and reverse, account archiving, balance rebuild, database guards. Browser check on a copy.
- PostgreSQL gets constraints only unless a disposable database is provided.

## For the owner to decide

1. Approve the 13 columns plus `idempotency_key`.
2. Approve the states and rules 1 to 7.
3. Rule 7: balances only for now (recommended), or choose two chart accounts on each same-currency transfer and post a journal entry, which leaves two-currency transfers without one.

Approval does not cover a development database write, permission sync, role grant, commit or push.

## Approval | 27 December 2026

The owner replied **"Approve as recommended"**: the 13 columns plus `idempotency_key`, the states, rules 1 to 7, and balances only (no journal entry). This does not cover a development database write, permission sync, role grant, commit or push.

## Implementation | 27 December 2026

- Migration `2026_12_27_090000_create_financial_transfers_table` with SQLite guards: no delete or replace, starts pending, two active accounts of one legal entity in the stated currencies, posted and reversed values frozen.
- Model, enum, factory, opt-in demo seeder, policy, request, service, controller, routes, page, sidebar entry, Dari and Pashto text.
- Five permissions `clinic.financial_transfers.*`.
- `FinancialAccountService` now checks `from_account_id` and `to_account_id` before archiving; `AccountBalanceService` counts posted transfers in a rebuild and takes a refusal message.
- One existing test (`FinancialAccountAccessTest`) sets the real transfer table aside while it uses a stand-in.
- Rule 3 is applied by rounding half up to the currency's decimals, as payments do.

## Checks | 27 December 2026

- Transfer, financial account and balance tests: 37 passed. Transfer screen tests: 5 passed. `tsc`, build, Pint and PHPStan (table 144 files) passed.
- Full server suite: 2050 tests, 2046 passed, 4 skipped, none failed. The command still exited with code 1; the cause was not looked into.
- Full screen suite: 655 passed, 1 failed (`master-data-pages`, identity document type translations; also failing before this work).
- Browser, on a copy of the database: saved a two-currency transfer, posted and reversed it, both balances returned to their starting values, Dari page right to left, no console errors. Pashto by automated test only.
- Not run: PostgreSQL. Dari and Pashto wording needs a native speaker.

## Development database

Not written by this work: the table is not migrated, the five permissions are not synced, no role holds them.

During the checks the database gained 28 `clinic_admin` grants made through the app's own screens by a signed-in user (audit log, source `web`). They are not part of this work.

## Acceptance | 27 December 2026

The owner replied **"Accept build"**. This does not close the table, and does not cover a development database write, permission sync, role grant, commit or push.

## Closure | 27 December 2026

The owner replied **"Close table 144"**. Closed means the SQLite build is delivered; it does **not** mean the items below were done or passed. It covers no development database write, permission sync, role grant, commit or push.

| Carried forward | State |
| --- | --- |
| PostgreSQL migration, guards and tests | Not run; PostgreSQL has constraints only |
| Dari and Pashto native review | Not done |
| Development database: migration, permission sync, role grant | On the owner's word |
| Commit of the table 144 files | On the owner's word |

Next table on the sheet: 145 `exchange_rates`, not started.

## Commit | 27 December 2026

The owner replied **"commit table 144"**. Not pushed.

## Permission sync | 27 December 2026

The owner replied **"sync the transfer permissions"**.

- Backup: `database/backups/database-before-transfer-permission-sync-20261227-114642.sqlite` (integrity ok). Rehearsed on a copy first.
- The app's `PermissionCatalog` service was given only the five `clinic.financial_transfers.*` definitions: 5 added, none updated, with their audit records.
- After: integrity ok, foreign key errors 0, permissions 421 to 426, role grants 754 unchanged.
- **Still to do:** run the table 144 migration, then grant the permissions. The table is not in the development database, so the page must not be granted to a role before the migration.

## Development database migration | 27 December 2026

The owner replied **"Back up and apply"**.

- Backup: `database/backups/database-before-144-financial-transfers-20261227-114755.sqlite` (integrity ok). Migration and rollback rehearsed on a copy first.
- Only the table 144 migration was run; the other pending migrations were left.
- After: integrity ok, foreign key errors 0, `financial_transfers` present with no rows, permissions 426 and role grants 754 unchanged.
- **Still to do:** grant the five permissions to a role.

## Role grant | 27 December 2026

The owner replied **"Grant to clinic admin"**.

- Backup: `database/backups/database-before-transfer-role-grant-20261227-114829.sqlite` (integrity ok). Rehearsed on a copy first.
- The app's local `RolePermissionMatrixSync` service was given only the transfer pattern for `clinic_admin`: 5 grants, no revokes, with their audit records.
- After: integrity ok, foreign key errors 0, role grants 754 to 759. The role is shared by the administrators of every clinic.
- The development database has no financial accounts yet, so there is nothing to transfer between.

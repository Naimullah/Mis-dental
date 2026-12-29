# Table 144 `financial_transfers` | Closed 29 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size L · 4 days · **Protected**

**Accepted and closed.** The owner accepted the original SQLite build on 27 December and the revised build after the [29 December reinspection](#reinspection--29-december-2026).

## Original inspection | 27 December 2026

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

## Reinspection | 29 December 2026

The SQLite implementation is present in commit `b6a518c`. Commit `8474987` records migration, permission sync and grants. Read-only inspection confirmed the development database contains the transfer table, all five active permissions and five grants for clinic_admin. It has zero financial accounts and zero transfers. No demo data was added.

### Existing implementation

- [Migration](../../database/migrations/finance/2026_12_27_090000_create_financial_transfers_table.php), [model](../../app/Models/Finance/FinancialTransfer.php), [enum](../../app/Enums/FinancialTransferStatus.php), [factory](../../database/factories/Finance/FinancialTransferFactory.php) and [opt-in seeder](../../database/seeders/Finance/FinancialTransferSeeder.php).
- [Routes](../../routes/financial-transfers.php), [controller](../../app/Http/Controllers/Clinic/Finance/FinancialTransferController.php), [policy](../../app/Policies/FinancialTransferPolicy.php), [request](../../app/Http/Requests/FinancialTransferRequest.php), [service](../../app/Services/Finance/FinancialTransfers.php) and [React workflow](../../resources/js/pages/clinic/financial-transfers/index.tsx). Search, filters, sorting, pagination, named actions and localized states are present.
- Both balances change in one audited transaction. Repeating an identical create returns the existing transfer. A repeated post or reversal returns a validation error without moving funds twice. The approved workflow leaves journal_entry_id empty. Account archiving and balance rebuilds account for both sides.
- No matching transfer table or fields were found in the legacy source or the schemas of `D:\dental\dentalMIS\database\database.sqlite` and `p03_dev.sqlite`.

### Prerequisite evidence

| Parent | Verified scope |
| --- | --- |
| [clinics](../../P05-module-review.md#L345) | Owner sign-off on 5 December |
| [currencies](currencies-locales-sqlite-acceptance-2026-12-07.md) | SQLite acceptance on 7 December. PostgreSQL deferred |
| [financial_accounts](financial-accounts-081-step1-inspection-2026-12-20.md#L179) | Closed on 21 December with PostgreSQL waived |
| [journal_entries](journal-entries-137-step1-inspection-2026-12-26.md) | Draft scope closed on 27 December. [Table 143](journal-entry-lines-143-step1-inspection-2026-12-27.md) accepted posting, reversal and the isolated PostgreSQL journal rule test on 29 December |

### Confirmed schema and workflow

The existing migration and development SQLite schema agree. Retain the 13 requested definitions and the already approved idempotency key. No table rebuild or new column is proposed.

| Column | Type | Required | Protection |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | PK, SQLite integer autoincrement |
| clinic_id | BIGINT | Yes | clinics.id |
| transfer_no | VARCHAR(40) | Yes | Unique within clinic |
| from_account_id | BIGINT | Yes | Tenant FK to financial_accounts |
| to_account_id | BIGINT | Yes | Tenant FK to financial_accounts, different from source |
| from_amount | NUMERIC(19,4) | Yes | Positive |
| from_currency_code | CHAR(3) | Yes | currencies.code |
| to_amount | NUMERIC(19,4) | Yes | Positive |
| to_currency_code | CHAR(3) | Yes | currencies.code |
| exchange_rate_snapshot | NUMERIC(20,10) | Yes | Positive, 1 for the same currency |
| journal_entry_id | BIGINT | No | Tenant FK to journal_entries |
| status | VARCHAR(40) | Yes | CHECK and PHP enum, defaults to pending |
| transferred_at | TIMESTAMPTZ | Yes | Service stores the selected date at midnight |
| idempotency_key | VARCHAR(160) | Yes | Additional approved column, unique within clinic |

Retain the existing state transitions. Create and Edit leave a transfer pending. Post moves pending to posted and moves both balances. Cancel moves pending to reversed without moving money. Reverse moves posted to reversed and restores both balances. Cancel and Reverse require a reason. Reversed is terminal. There is no delete or restore action.

### Baseline results and proposed changes

- The [transfer tests](../../tests/Feature/FinancialTransferTest.php), financial account access and schema tests, and balance tests passed on in-memory SQLite, 37 tests with 658 assertions. All 5 [React tests](../../tests/frontend/financial-transfers.test.tsx) passed.
- Headless Edge with synthetic data passed edit, empty and access-denied checks in English, Dari and Pashto. The form fit widths of 375 and 1280 pixels with LTR amounts in RTL locales. No live requests were made.
- The browser displayed 0.0142914286 for 700 AFN sent and 10.004 USD received in each locale. The service rounds to 10.00 USD before calculating 0.0142857143. Use the same currency and rate rounding for the preview. Check the stored rate alongside both amounts to detect SQLite precision loss.
- Add the clinic constraint to the post-save verification query, which currently reloads by ID alone. The transfer ID comes from the current write. No cross-clinic disclosure was demonstrated.
- Add real two-clinic tests. Existing coverage uses a missing clinic and restricted branches in the same clinic. Extend coverage for retries, rounding, search, filters, ordering and pagination.
- PostgreSQL guards and a full PostgreSQL application run remain outside the prior SQLite sign-off. Native review of translations is outstanding.

### Owner approval | 29 December 2026

The owner replied **“Approve existing schema and workflow”** and **“Approve targeted fixes and tests”**. This confirms the 13 requested columns, the existing clinic-unique idempotency key, balance-only posting and the state transitions above. No transfer table was rebuilt.

### Changes | 29 December 2026

- The controller supplies currency minor units for authorized create and edit choices. The React preview uses integer arithmetic to round each amount half up to its currency precision, then divides the received amount by the sent amount and rounds half up to ten decimal places.
- The service verifies the saved transfer by clinic and ID. Both amounts and the rate must match the intended values. Precision loss rolls back the transaction and leaves a refusal audit record.
- Tests use two clinics with independent accounts and transfers that share a number and idempotency key. They check tenant isolation, rejected links and unchanged balances. Other tests cover repeated submissions after posting and reversal, signed audit records, mixed currency precision, failed writes, sorting, filters and page links.
- The updated page in headless Edge showed **0.0142857143** for 700 AFN sent and 10.004 USD entered, matching the server calculation for 10.00 USD received. English, Dari and Pashto passed at 375 and 1280 pixels, including RTL layout, LTR amounts, empty and denied states. Browser checks used synthetic data with local request interception. Laravel tests exercised writes separately.

### Final verification | 29 December 2026

The in-memory SQLite run passed **41 tests with 759 assertions** across FinancialTransferTest, FinancialAccountAccessTest, FinancialAccountSchemaTest and AccountBalanceTest. All **8 React tests** in financial-transfers.test.tsx passed. The review covered the six changed transfer files. Pint and PHPStan passed on the three PHP files. TypeScript and the scoped Git whitespace check passed.

No persistent database changes, migrations, permission updates, role grants or commits were made during this review. PostgreSQL and native translation review remain outside this verification.

### Micro-checkpoints for the 29 December review

The owner accepted all 22 applicable checkpoints. Checkpoints 19 and 21 are N/A for the reasons below.

- [x] 01 Inspect
- [x] 02 Confirm existing schema and states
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
- 19 Delete / restore is N/A because the approved protected lifecycle preserves every row through cancellation or reversal.
- [x] 20 Localization
- 21 Exports is N/A because this transfer workflow includes no export requirement.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

### Final owner sign-off | 29 December 2026

The project owner wrote **“Accept build and close table 144”**. This closes the revised financial transfer build within the verified SQLite and browser scope. PostgreSQL verification and native translation review remain outstanding. Work stopped at table 144.

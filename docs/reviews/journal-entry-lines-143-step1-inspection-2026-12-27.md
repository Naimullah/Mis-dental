# Table 143 `journal_entry_lines` | Step 1 inspection and approval request | 27 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size M (2 days) | **Protected** | **Closed by the owner on 27 December 2026 with work carried forward: PostgreSQL, the development database and native language review.**

## Inspection

- **New app:** no migration, model, factory, seeder, policy, request, service, controller, route, page, permission or test for `journal_entry_lines`. The only mentions are `FinancialAccountService` (it already lists the table as a dependent, checked through `financial_account_id`) and comments saying posting waits for it.
- **Legacy (`D:\dental\dentalMIS`):** a text search of `app`, `database`, `routes` and `resources/js` for journal, ledger, debit and chart-of-account found nothing, and no `Schema::create` there names a journal or ledger table. No fields to list or map.
- **Documents:** data dictionary S10.13 lists exactly the nine sheet columns, all "Proposed". Its rule: "Debits equal credits, linked accounts and proper currency precision." The blueprint review adds a one-side CHECK and says balance needs a posting service plus a deferred constraint trigger.
- **Other sessions:** no session is working on table 143 or `journal_entries`. Table 142's work is uncommitted in the same folder and touches shared files (`bootstrap/app.php`, `Permission.php`, `config/permissions.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, language files).
- **Development database (read-only):** `journal_entry_lines` is missing. `journal_entries`, `chart_of_accounts`, `financial_accounts` and `accounting_periods` exist and are empty. There are **no `clinic.journal_entries.*` permission rows**, so nobody can use the journal page there yet.
- **Tests run today, in-memory SQLite:** journal entry, chart of accounts, accounting period and financial account tests: 33 passed, 734 assertions.

## Dependencies

| Table | Record found |
| --- | --- |
| `journal_entries` (137) | **Built, applied to the development database, and closed by you on 27 December for the draft part only.** Balance rule, posting, reversal and the PostgreSQL test were carried to table 143. |
| `clinics` | Recorded SQLite acceptance |
| `clinic_branches` | SQLite acceptance, 7 December |
| `financial_accounts` (081) | Closed 21 December, PostgreSQL waiver |
| `chart_of_accounts` (116) | **Built and applied, but no owner sign-off found** |
| `accounting_periods` (117, needed for posting) | Built and applied, **not closed by you** |

The sheet lists "Used later by: none" and does not list `accounting_periods`; posting as approved for table 137 needs it.

## What this table really includes

The nine columns, plus the work table 137 left behind: replace the `journal_entries_unposted` trigger with the balance rule, then posting and reversal. The sheet's 2 days were not sized for that extra work.

## Proposed schema (additive)

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | FK `clinics.id` |
| `journal_entry_id` | BIGINT | Yes | `(clinic_id, journal_entry_id)` to `journal_entries` |
| `account_id` | BIGINT | Yes | `(clinic_id, account_id)` to `chart_of_accounts` |
| `financial_account_id` | BIGINT | No | `(clinic_id, financial_account_id)` to `financial_accounts` |
| `branch_id` | BIGINT | No | `(clinic_id, branch_id)` to `clinic_branches` |
| `debit` | NUMERIC(19,4) | Yes | 0 or more |
| `credit` | NUMERIC(19,4) | Yes | 0 or more; exactly one of `debit`, `credit` is above 0 |
| `description` | TEXT | No | At most 1000 characters |

Indexes on `clinic_id` and each of the four links. No extra columns: who and when come from the audit log, and lines are listed by `id`. New migration only; no existing table is altered. The SQLite trigger on `journal_entries` is dropped and replaced.

## Proposed rules

**Lines**

- Lines are added, edited and removed only while the entry is a draft. Lines of posted, reversed and voided entries are frozen, in the service and by database triggers.
- `account_id`: an active, unarchived account of the clinic with no child accounts.
- `financial_account_id`: active and unarchived, same legal entity and currency as the entry; a branch account only on a line of that branch.
- `branch_id`: if the entry has a branch, every line takes that branch. If the entry has none, a line may name any branch of the entry's legal entity, or none.
- Amounts: more decimals than the currency allows are **refused, not rounded**. Each amount is below 100,000,000,000 so SQLite sums stay exact; totals are compared as whole ten-thousandths, not floating point.
- A change to the entry's legal entity, branch or currency is refused if existing lines would no longer fit.

**Posting** (rules you approved for table 137)

- At least two lines, total debit equals total credit, an open accounting period of the legal entity covers the date, and the poster is not the creator when another administrator exists. Accounts are checked again at posting.

**Reversal**

- One action, with a reason and a date in an open period: it creates a posted entry with debit and credit swapped, linked by `reversal_of_id`, and marks the original `reversed`, in one transaction. The person reversing creates and posts it; the two-person rule does not apply to reversals.

## Access

- New permissions `clinic.journal_entry_lines.view`, `.create`, `.update`; default deny, Critical; no role granted. Removing a draft line needs `.update`.
- Lines also need view access to their entry. Posting and reversal keep the existing `clinic.journal_entries.post` and `.reverse`.
- Branch users see only entries of their branches. Entries without a branch stay administrator-only.

## Screen and tests

- A lines page for one entry, opened from Journal entries: list, search by account or description, pagination, form, debit and credit totals with the difference. The Post and Reverse buttons become live and the "not available yet" note goes. English, Dari, Pashto, RTL; validation, empty, loading and access-denied states.
- Tests: the sheet's cases, plus unbalanced entry refused, posted lines frozen, closed period refused, reversal linked to the original, and the old "posting refused" tests updated.
- Demo seeder: opt-in, local or testing SQLite, one balanced draft with synthetic accounts.
- Exports: N/A.

## Changes to other tables' code

- `journal_entries` service, controller, page and tests (posting and reversal).
- `chart_of_accounts` service (table 116): refuse changing `account_class` or `normal_balance` of an account that has posted lines, so history is not reinterpreted. Archiving stays allowed; new lines refuse archived accounts.

## PostgreSQL

The sheet says keep the table open until the PostgreSQL rule passes on an approved disposable database. That is not possible today:

- Table 137 recorded that no PostgreSQL server was found on this machine.
- The `financial_accounts` migration **refuses PostgreSQL**, so the migration chain cannot reach this table there.
- `journal_entries` has no PostgreSQL guards, only constraints.

So SQLite can be finished now, and the table stays open for PostgreSQL unless you waive it.

## For you to decide

1. **Columns:** confirm the nine, with the constraints above.
2. **Parents:** allow table 143 to be built on `chart_of_accounts` (116) and `accounting_periods` (117) although you have not signed them off? This does not close them.
3. **Scope:** include posting and reversal here, as carried from table 137?
4. **Rules:** confirm the line rules, including removal of draft lines and leaf accounts only.
5. **Access:** the three new permissions and branch limits?
6. **Table 116 change:** allow the class and normal-balance lock?
7. **PostgreSQL:** (a) build SQLite now and keep the table open (recommended), or (b) waive PostgreSQL at close. A test also needs a disposable database and PostgreSQL support for `financial_accounts`, which is separate work.

**Recommended:** yes to 1 to 6, and (a) for 7. This approval would not cover a development database write, permission sync, role grant or commit.

## Checkpoints

At Step 1: 01 awaiting acceptance, 02 awaiting written approval, 03 onward not started. See the approval and build records below.

## Approval | 27 December 2026

The owner replied **"Approve as recommended"**: yes to 1 to 6, and (a) for 7 (build SQLite now, keep the table open for PostgreSQL). No development database write, permission sync, role grant or commit is covered.

## Implementation | 27 December 2026

- **Built:** migration `database/migrations/finance/2026_12_27_080000_create_journal_entry_lines_table.php`; `JournalEntryLine` model, factory and seeder (opt-in demo, local/testing SQLite); `JournalEntryLines` and `JournalLineRules` services; request, controller, routes in `routes/journal-entries.php`; permissions `clinic.journal_entry_lines.view` / `.create` / `.update`; page `clinic/journal-entries/lines`; Dari and Pashto strings (machine drafted, need native review).
- **Carried from table 137, now built:** balance trigger in place of `journal_entries_unposted`, a database guard that only a posted reversing entry can mark an entry reversed, posting, reversal, and live Lines, Post and Reverse buttons.
- **Table 116:** class and normal balance of an account with posted lines can no longer change.
- **Shared files touched:** `Permission.php`, `config/permissions.php`, the two language files. `bootstrap/app.php` was not changed for this table.
- Line forms show financial account codes and names to holders of the line permissions, never the identifier.

## Checks

- Journal, chart of accounts, accounting period, financial account, expense and payroll payment tests (in-memory SQLite): 115 passed. Journal and chart tests again after the last code changes: 24 passed.
- Screen tests `journal-entry-lines` and `journal-entries`: 9 passed. `tsc` and `npm run build` passed.
- Full server suite: 2041 tests, 2036 passed, 1 failed; the other 4 are reported as neither. The failure is `SessionProcedureAccessTest` (not changed here), which searches audit rows for short strings such as `1400`, probably matched by chance in a random hash; its file passed on its own, 8 of 8. Uncommitted table 142 work was in the folder during the run.
- Full frontend suite: 650 passed, 1 failed (`master-data-pages`, identity document types "offers translations" test, already recorded as failing under table 137).
- Pint passed on the new and changed PHP files. PHPStan: the new files pass; `ChartOfAccounts.php` keeps six findings in code that was there before.
- `vp check` reports formatting in the four journal screen and test files; `journal-entries/index.tsx` already failed it before this work. Not reformatted.
- Browser, on a throwaway copy of the database with a synthetic user: refusal of extra decimals, add and remove a line, Post held while unbalanced, post, locked lines, reverse, and the lines page in Dari right to left; no console errors. Pashto was checked by tests only. The server and copy were removed; the development database checksum is unchanged.
- **PostgreSQL not run.** It gets constraints only; no guards or deferred balance trigger.

## Development database

Not written. The migration and the permission sync are pending the owner's word. A sync would also add the other finance permissions that are still unsynced, and cannot be limited.

## Acceptance | 27 December 2026

The owner replied **"Accept build"**. This does not close the table, and does not cover a development database write, permission sync, role grant or commit.

## Closure | 27 December 2026

The owner replied **"Close table 143"**. This replaces the earlier choice (7a) to keep the table open for PostgreSQL. Closed means the SQLite build is delivered; it does **not** mean the items below were done or passed. It covers no development database write, permission sync, role grant or commit, and does not close table 116 or 117.

| Carried forward | Where it is done |
| --- | --- |
| PostgreSQL guards, deferred balance trigger and their test on a disposable database: **not written and not run**; `financial_accounts` also needs PostgreSQL support first | When a test server exists |
| Migration `2026_12_27_080000_create_journal_entry_lines_table.php` on the development database, then `permissions:sync --apply` | On the owner's word, after a backup |
| Commit of the table 143 files; some shared files also hold uncommitted table 142 work | On the owner's word |
| Native review of the Dari and Pashto text | Language review |

Next table on the sheet: 144 `financial_transfers`, not started.

## Development database write | 27 December 2026

The owner replied **"Back up and apply"**.

- Backup: `database/backups/database-before-143-journal-entry-lines-20261227-110340.sqlite` (integrity ok).
- Rehearsed on a copy of the backup, including rollback. Then ran only `2026_12_27_080000_create_journal_entry_lines_table.php`.
- After: integrity ok, foreign key errors 0, tables 175 to 176, migrations 180 to 181, `journal_entry_lines` empty, `journal_entries_unposted` replaced by the balance and reversal guards. Permissions (413) and role grants (718) unchanged. Other pending migrations were left pending.
- **Still to do:** `php artisan permissions:sync --apply` and role grants for the journal permissions. Until then nobody can use the journal pages there. The sync cannot be limited and also adds other unsynced permissions.

## Commit | 27 December 2026

The owner replied **"commit tables 142 and 143"**. Committed together with table 142, as they share files. Not pushed.

## Journal permission sync | 27 December 2026

The owner replied **"sync the journal permissions"**.

- Backup: `database/backups/database-before-journal-permission-sync-20261227-110945.sqlite` (integrity ok). Rehearsed on a copy first.
- A plain `permissions:sync --apply` would have added 29 permissions. Instead the app's `PermissionCatalog` service was given only the journal definitions: 8 added (five `clinic.journal_entries.*`, three `clinic.journal_entry_lines.*`), none updated, with their audit records.
- After: integrity ok, foreign key errors 0, permissions 413 to 421, role grants 718 unchanged.
- The other 21 unsynced permissions (payroll payments, expenses, expense payments, documents and allocations) were left as they were.
- **Still to do:** grant the journal permissions to a role. Until then nobody can use the journal pages.

## Journal role grant | 27 December 2026

The owner replied **"Grant to clinic admin"**.

- Backup: `database/backups/database-before-journal-role-grant-20261227-111027.sqlite` (integrity ok). Rehearsed on a copy first.
- The app's local `RolePermissionMatrixSync` service was given only the journal patterns for `clinic_admin`: 8 grants, no revokes, with their audit records.
- After: integrity ok, foreign key errors 0, role grants 718 to 726. The role is shared by the administrators of every clinic; 2 users hold it.
- The development database has no accounts and no accounting periods yet. An entry can be drafted, but lines need accounts and posting needs an open period.

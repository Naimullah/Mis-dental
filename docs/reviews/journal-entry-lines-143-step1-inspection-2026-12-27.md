# Table 143 `journal_entry_lines` | Closed 29 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size M (2 days) | **Protected**

**Accepted and closed.** The owner accepted the revised build after the approved disposable PostgreSQL rule test passed on 29 December. See the [reinspection](#reinspection--29-december-2026) for the verified scope.

## Original inspection | 27 December 2026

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

## Reinspection | 29 December 2026

The owner previously approved all nine definitions and the draft-only removal rule on 27 December. The [migration](../../database/migrations/finance/2026_12_27_080000_create_journal_entry_lines_table.php) and read-only development SQLite schema match the nine-column table above. SQLite implements the identity key as INTEGER PRIMARY KEY AUTOINCREMENT. The migration has four tenant foreign keys and four indexes that each start with clinic_id. Each line requires exactly one positive side. Currency precision is enforced by refusing extra decimals under the approved rule.

- Found the [model](../../app/Models/Finance/JournalEntryLine.php), [factory](../../database/factories/Finance/JournalEntryLineFactory.php), [seeder](../../database/seeders/Finance/JournalEntryLineSeeder.php), [routes](../../routes/journal-entries.php), [controller](../../app/Http/Controllers/Clinic/Finance/JournalEntryLineController.php), [request](../../app/Http/Requests/JournalEntryLineRequest.php), [policy](../../app/Policies/JournalEntryPolicy.php), [service](../../app/Services/Finance/JournalEntryLines.php), [line rules](../../app/Services/Finance/JournalLineRules.php) and [React page](../../resources/js/pages/clinic/journal-entries/lines.tsx).
- No matching journal or ledger table was found in the legacy source or the schemas of `D:\dental\dentalMIS\database\database.sqlite` and `p03_dev.sqlite`. There are no legacy fields to map.
- All five parents exist in development SQLite. [Clinics](../../P05-module-review.md#L345) received owner sign-off on 5 December. [Clinic branches](Dental-MIS-v5.1-CRUD-inspection.md#L1097) were accepted for SQLite on 7 December. [Financial accounts](financial-accounts-081-step1-inspection-2026-12-20.md#L179) closed on 21 December with PostgreSQL waived. [Journal entries](journal-entries-137-step1-inspection-2026-12-26.md) closed for drafts on 27 December. No separate owner sign-off was found for chart_of_accounts. The owner previously permitted using it and [accounting periods](accounting-periods-117-step1-inspection-2026-12-23.md) for this build. That decision did not close either parent.

### Baseline checks

- In-memory SQLite passed JournalEntryLineTest and JournalEntryTest, 23 tests and 472 assertions. The two journal React suites passed 9 tests.
- Headless Edge with synthetic Inertia data passed edit, empty and access-denied checks in English, Dari and Pashto. The form fit 375 and 1280 pixel viewports, kept numeric inputs left to right, locked the header branch and disabled unbalanced posting. Browser requests were intercepted locally.

### Approved scope | 29 December 2026

Keep the nine columns unchanged. Limit the financial account choices sent by the server to the authorized branch and compatible shared accounts. Before this correction, React filtered the list after the server had sent other branches' account labels.

Add a forward PostgreSQL migration for draft-only changes, posted and reversed history, and deferred posting balance checks. Test the journal migrations on a new loopback-only disposable cluster with synthetic parent data. The [financial accounts migration](../../database/migrations/finance/2026_12_21_100000_create_financial_accounts_table.php) refuses PostgreSQL, so this isolated rule test cannot verify the full migration chain.

The project owner wrote **“Approve as recommended”** in response to the reinspection and proposal, including disposable PostgreSQL testing. The approval covers the scope above. Final build acceptance and closure remain separate.

### Implementation and verification | 29 December 2026

- The [line controller](../../app/Http/Controllers/Clinic/Finance/JournalEntryLineController.php) filters branches and financial accounts before returning names, choices, lines or totals. Compatible shared accounts remain available. The [journal list](../../app/Http/Controllers/Clinic/Finance/JournalEntryController.php) excludes entries containing branches the user cannot view. For entries without a header branch, the policy and services require access across the affected branches. They reject unauthorized additions, moves, changes, removal and posting.
- The new [PostgreSQL migration](../../database/migrations/finance/2026_12_29_110000_guard_postgres_journal_entries_and_lines.php) keeps the original schema. It serializes line writes with posting, restricts line changes to drafts and preserves finalized history. A deferred constraint trigger checks the open period, account compatibility, precision, minimum of two lines and exact debit and credit totals. Reversals must mirror the original lines, including repeated amounts. The migration does nothing on SQLite.
- The [PostgreSQL rule test](../../tests/Feature/JournalEntryLinePostgresTest.php) passed on PostgreSQL 16.16 with **57 assertions**. The test applied the real chart, period, journal header, line and guard migrations. It exercised guard rollback and reapplication, four composite foreign keys, incompatible links, single-sided amounts, currency precision, a period in the `closing` state, inactive accounts, draft voiding, history retention and reversal. An unbalanced post succeeded at UPDATE and failed at COMMIT, leaving the entry in draft. A concurrent insert waited on the posting transaction and timed out. A retry after commit was rejected.
- Both PostgreSQL runs used fresh password-protected clusters bound to 127.0.0.1 with synthetic clinics, users, currencies, legal entities, branches and financial accounts. Each server was stopped and its temporary directory verified removed. The test requires explicit `JOURNAL143_PG_DIR`, `JOURNAL143_PG_PORT` and `JOURNAL143_PG_PASSWORD` settings and checks the actual data directory before creating its schema. The isolated test establishes the journal rule only. Full application deployment on PostgreSQL remains unverified.
- In-memory SQLite passed **49 tests with 1,047 assertions** across JournalEntryLineTest, JournalEntryTest, ChartOfAccountsSchemaTest, FinancialAccountAccessTest, FinancialAccountSchemaTest and AccountingPeriodTest. The [line tests](../../tests/Feature/JournalEntryLineTest.php) cover the branch restrictions on account choices, list visibility, line writes and posting. Both journal React suites passed **9 tests**. The browser results above still apply to the unchanged React components.
- Reviewed the scoped diff. Pint and PHPStan passed on all eight changed PHP files. No persistent database migration, permission sync, role grant or commit was performed in this review.

### Checkpoints

The owner accepted all 23 applicable checkpoints. The approved scope excludes exports.

- [x] 01 Reinspection approved 29 December
- [x] 02 Nine-column schema approved 27 December
- [x] 03 Original migration accepted on SQLite
- [x] 04 Model
- [x] 05 DB integrity including the isolated PostgreSQL rule test
- [x] 06 Validation
- [x] 07 Service on SQLite
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP response scope
- [x] 11 Listing and account choices
- [x] 12 Search
- [x] 13 Sorting by line ID under the approved scope
- [x] 14 Filtering by account or description
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- [x] 19 Approved draft removal only. Posted history is retained and corrected through reversal.
- [x] 20 Localization within the accepted scope. Native review remains separate.
- 21 Exports is N/A because the approved scope explicitly excluded exports.
- [x] 22 Automated tests including PostgreSQL
- [x] 23 Acceptance tests
- [x] 24 Close

### Final owner sign-off | 29 December 2026

After reviewing the reported results, the project owner replied **“Approve as recommended”** to the request to accept the build and close table 143. This accepts the revised branch controls and the isolated PostgreSQL rule test. The full PostgreSQL migration chain remains unverified because the financial accounts migration requires SQLite. No database changes, role grants or commits were made at closure. Work stopped at table 143.

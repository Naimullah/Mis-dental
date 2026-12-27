# Table 137 `journal_entries` | Step 1 inspection and approval request | 26 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size L (working days 228–231) | **Protected** | **Closed by the owner on 27 December 2026 with work carried forward: posting and reversal (table 143), PostgreSQL, and the permission sync.**

## Inspection

- **New app:** nothing is built for `journal_entries`: no migration, model, seeder, policy, service, controller, route, page or permission. `FinancialAccountService` already names the future `journal_entry_lines`.
- **Legacy (`D:\dental\dentalMIS`):** no journal or ledger table, model or route. Nothing to list or map.
- **Documents:** data dictionary S10.07 lists 15 Proposed columns plus the review addition `reversal_of_id`: "balanced, immutable posted ledger; controlled reversal". The blueprint review adds a unique source event and says balance needs a posting service plus a deferred constraint trigger. Lines are table 143 `journal_entry_lines`.
- **Development database (read-only):** 2 registered legal entities, one per clinic; `accounting_periods` exists and is empty; `chart_of_accounts` is not applied.

## Dependencies

| Table | Record found |
| --- | --- |
| `clinics`, `users` | Recorded SQLite acceptance |
| `clinic_branches` | SQLite acceptance, 7 December |
| `currencies` | SQLite acceptance, 7 December |
| `clinic_legal_entities` | Owner acceptance for SQLite; PostgreSQL verification outstanding |

Related, not on the card: `accounting_periods` (table 117) is built but its record shows the owner has not closed it.

Accounting period, legal entity and currency tests matched by name: 24 passed on in-memory SQLite today.

## Two limits on this table

1. **No lines yet.** Balance, and therefore posting and reversal, cannot be decided without `journal_entry_lines` (table 143), which also needs `chart_of_accounts`.
2. **No PostgreSQL server** was found on this machine. The card says to keep this table open until the PostgreSQL rule passes on an approved disposable database.

## Proposed schema

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | FK to `clinics.id` |
| `legal_entity_id` | BIGINT | Yes | `(clinic_id, legal_entity_id)`; registered entity |
| `branch_id` | BIGINT | No | `(clinic_id, branch_id)`; must belong to the legal entity; empty means the whole entity |
| `journal_no` | VARCHAR(40) | Yes | Unique within clinic; generated as `JE-000001` |
| `accounting_date` | DATE | Yes | A real date |
| `currency_code` | CHAR(3) | Yes | FK to `currencies.code`; active |
| `description` | TEXT | No | At most 1000 characters |
| `source_module` | VARCHAR(160) | Yes | `manual` for entries typed on the page |
| `source_event_key` | VARCHAR(160) | Yes | Unique with clinic and source module |
| `status` | VARCHAR(40) | Yes | `draft`, `posted`, `reversed`; CHECK and PHP enum |
| `created_by` | BIGINT | Yes | FK to `users.id` |
| `posted_by`, `posted_at` | BIGINT, TIMESTAMPTZ | No | Set together, only by posting |
| `created_at` | TIMESTAMPTZ | Yes | Set once |
| `reversal_of_id` | BIGINT | No | `(clinic_id, reversal_of_id)`; one reversal per original |

No `deleted_at`: rows are never deleted. SQLite triggers guard deletion, fixed identity and allowed moves. PostgreSQL gets constraints only until a test server exists.

## Proposed states

| Move | Rule |
| --- | --- |
| `draft` → `draft` | Edit date, description, branch, currency, legal entity |
| `draft` → `reversed` | Void a draft, with a reason |
| `draft` → `posted` | Balanced, in an open accounting period of the legal entity; a different user from the creator when another administrator exists |
| `posted` → `reversed` | Only by creating, in the same transaction, a posted reversing entry that links through `reversal_of_id` |
| `reversed` | Final |

## Recommended way to build it

Build the table, drafts (create, edit, void), access, screen and audit now. **Posting stays refused**, in the service and by a database trigger, because no entry has lines to balance. Table 143 then adds the lines, the balance rule (including the PostgreSQL deferred trigger), posting and reversal. Table 137 stays open until then and until the PostgreSQL test passes, so checkpoint 24 is not signed and posting and reversal tests wait.

The alternative is to build tables 137 and 143 together now. It needs `chart_of_accounts` accepted and applied first.

## Proposed access

- Permissions `clinic.journal_entries.view`, `.create`, `.update`, and additionally `.post` and `.reverse`; default deny, Critical sensitivity. No role is granted them.
- Entries of a branch need the permission at that branch. Entries without a branch are for clinic administrators only.

## Screen and tests

- One React page: list, search by number or description, filters for legal entity, branch and state, sorting, pagination, a draft form and one named button per allowed action. English, Dari and Pashto, right-to-left, validation, loading, empty and access-denied states.
- Tests now: audited create and update, cross-clinic refusal, duplicate `journal_no`, invalid moves, posting refused without lines, isolation, a user without the branch is denied, database guards.
- Checkpoint 21 (Exports): N/A.

## For the owner to decide

1. **Columns:** confirm the 15 definitions and `reversal_of_id`, with a generated `journal_no`.
2. **States:** confirm the moves above.
3. **Order:** build drafts now and leave posting to table 143 (recommended), or both tables together?
4. **Access:** the five permissions and branch limits above?
5. **PostgreSQL:** can you provide a disposable PostgreSQL database? Without one, this table cannot be closed.

**Recommended:** yes to 1, 2 and 4; build drafts now for 3; a test database for 5 whenever convenient. This approval would not cover any development database write, role grant or commit.

## Checkpoints

01 Inspect: evidence above, awaiting acceptance. 02 Approve schema: awaiting written approval. 03–20 and 22–24: not started. 21: N/A proposed.

## Approval | 26 December 2026

The owner replied **"Approve as recommended"**: columns, states and access approved; drafts first, posting with table 143. No PostgreSQL database was offered.

## Implementation | 26 December 2026

- **Built:** migration `database/migrations/finance/2026_12_26_230000_create_journal_entries_table.php`; `JournalEntryStatus`, `JournalEntry` model, factory and seeder (opt-in demo draft, local/testing SQLite); `JournalEntryPolicy`, request, `JournalEntries` service, controller, `routes/journal-entries.php`; permissions `clinic.journal_entries.view` / `.create` / `.update` / `.post` / `.reverse`; page `clinic/journal-entries` and sidebar link; Dari and Pashto strings (machine drafted, need native review).
- **Shared files touched:** `bootstrap/app.php`, `Permission.php`, `config/permissions.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, the two language files.
- Voiding a draft needs the `reverse` permission and a reason.
- Posting and reversal are refused by the service; a database trigger (`journal_entries_unposted`) also refuses posting.

## Left for table 143

- Replace `journal_entries_unposted` with the balance rule, including the PostgreSQL deferred trigger.
- Posting: balanced, an open accounting period of the legal entity, and a different user from the creator when another administrator exists.
- Reversal: the linked, posted reversing entry in one transaction.
- Tests: unbalanced entry cannot be posted; a reversal links to the original.

## Checks

- `JournalEntryTest`: 9 passed. Frontend: `journal-entries.test.tsx` 5 passed; full suite 618 passed, 1 failed (the known identity document types "Translations" test).
- Pint and PHPStan passed on the new PHP files, `Permission.php` and `config/permissions.php`; `bootstrap/app.php` and `HandleInertiaRequests.php` not checked. `tsc` and `npm run build` passed.
- Full server suite: 1982 tests, 1976 passed, 4 skipped, 2 failed (a missing Vite build file and a SQLite two-connection timing test). Both test files then passed on their own, 13 of 13. Another task's table 139 work was in the folder during the run.
- Browser, on a throwaway copy of the database: create a draft in English, Dari right to left, no console errors. Edit, void and branch limits were checked by tests only. The server and the copy were removed.
- **PostgreSQL not run.** It has constraints only.

## Development database

Not written. The migration and the permission sync are pending the owner's word.

## Acceptance

The owner replied **"Accept build"** for the draft part of table 137. This does not close the table, and does not cover a development database write, role grant or commit.

## Development database write | 27 December 2026

The owner asked to back up and apply, then chose **"Migration only"**: the permission sync would also have added the five `clinic.expenses.*` rows of the unaccepted table 139, and the command cannot be limited.

- Backup: `database/backups/database-before-137-journal-entries-20261227-080352.sqlite` (integrity ok).
- Ran only `2026_12_26_230000_create_journal_entries_table.php`. After: integrity ok, foreign key errors 0, 169 tables, `journal_entries` empty with 10 triggers, migrations 175, permissions 413 (unchanged), no role grants. Other pending migrations were left pending.
- **Still to do:** `php artisan permissions:sync --apply` for the five `clinic.journal_entries.*` permissions. Until then nobody can use the page.

## Closure | 27 December 2026

The owner replied **"Close table 137"**. This replaces the earlier plan to keep the table open until table 143 and the PostgreSQL test. Closed means the draft part is delivered; it does **not** mean the items below were done or passed.

| Carried forward | Where it is done |
| --- | --- |
| Balance rule, posting, reversal and their tests (unbalanced entry refused, reversal linked to original) | Table 143 |
| PostgreSQL rule and its test on a disposable database: **not run**, so checkpoint 24 is not signed | Table 143, or when a test server exists |
| `permissions:sync --apply` for the five journal permissions | With table 139 |
| Native review of the Dari and Pashto text | Language review |

Until table 143, every entry is a draft or a voided draft. Nothing was committed when this was written.

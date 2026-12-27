# Table 139 `expenses` | Inspection, approval and verification | 26–27 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size L · Working days 236–239 · Mutable

**Closed on 27 December 2026 within the verified scope.** The owner approved the inspection and schema on 26 December with “Approve as recommended” and accepted the build on 27 December with “Accept build”.

## Inspection before implementation

- The new app has no standalone `expenses` migration, table, model, route, controller, service, policy, request, permissions, factory, seeder, React page or tests. The existing [category routes](../../routes/expense-categories.php) manage reference data. The [recurring expense workflow](../../app/Services/Finance/RecurringExpenses.php) manages templates and already implements decimal rounding and transactional audit. Keep both workflows intact.
- [Suppliers::hasDependencies](../../app/Services/Inventory/Suppliers.php#L115) already checks `expenses` by clinic and supplier when the table exists. Preserve this guard. Archived expenses will still count as references.
- In `D:\dental\dentalMIS`, searches of the migrations, schema files, application, routes and UI found no matching expense implementation. Read-only inspection of `database/database.sqlite` and `database/p03_dev.sqlite` found no expense table. **There are no legacy table fields to map.** The legacy `database/seeders/RbacSeeder.php` defines `expenses.view`, `expenses.create`, `expenses.approve` and `expenses.reverse`.
- The v5.1 data dictionary, S10.09, reports partial form/list evidence. The separate report `D:\dental\expenses.xlsx` shows number, date, title, category, cashbox, expense account, amount and status. These are display headings. Keep cashbox selection with settlement. The 15 proposed definitions and two additions below match the v5.1 dictionary and this card. They supersede the older v5 draft's nullable branch, 64-character number, NUMERIC(18,4) and 24-character status for this proposal.

## Dependency evidence

| Parent | Acceptance and availability at inspection |
| --- | --- |
| `clinic_branches` | [SQLite accepted 7 December](Dental-MIS-v5.1-CRUD-inspection.md#L1097). Present with unique (clinic_id, id). |
| `clinics` | [Owner sign-off 5 December](../../P05-module-review.md#L345). Present. |
| `currencies` | [SQLite accepted 7 December](currencies-locales-sqlite-acceptance-2026-12-07.md). Present with unique code. |
| `expense_categories` | [Closed 23 December](expense-categories-115-step1-inspection-2026-12-23.md#L59). Present with unique (clinic_id, id). |
| `journal_entries` | [Table 137 review](journal-entries-137-step1-inspection-2026-12-26.md) has no final sign-off. The [migration in progress](../../database/migrations/finance/2026_12_26_230000_create_journal_entries_table.php) defines unique (clinic_id, id) and blocks posting pending journal lines. Absent from development SQLite at inspection. |
| `suppliers` | [Owner sign-off 24 December](suppliers-126-step1-inspection-2026-12-24.md#L36). Present with unique (clinic_id, id). |
| `users` | [SQLite sign-off recorded](Dental-MIS-v5.1-CRUD-inspection.md#L745). Present. User IDs are global. Verify acting membership and branch permissions in the service. |
| `chart_of_accounts` | Additional dependency for `account_id`. [Migration](../../database/migrations/finance/2026_12_23_180000_create_chart_of_accounts_table.php), model, service and page exist. Unique (clinic_id, id) is defined. No owner sign-off found. Absent from development SQLite at inspection. |

Six of seven listed parents have recorded SQLite acceptance. Confirm the remaining parent approvals and availability before applying the expense migration. Keep the foreign keys even when their columns are nullable. No PostgreSQL acceptance inferred.

## Proposed schema for approval

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key |
| clinic_id | BIGINT | Yes | clinics.id from authenticated context |
| branch_id | BIGINT | Yes | clinic_branches.id in the clinic and within the actor's access |
| category_id | BIGINT | Yes | expense_categories.id in the clinic |
| supplier_id | BIGINT | No | suppliers.id in the clinic |
| expense_no | VARCHAR(40) | Yes | Trimmed, nonblank, unique per clinic including archived rows |
| expense_date | DATE | Yes | Valid calendar date |
| currency_code | CHAR(3) | Yes | currencies.code, active on selection |
| amount | NUMERIC(19,4) | Yes | Positive after half-up rounding to currency minor units, using decimal arithmetic |
| description | TEXT | No | Optional details |
| status | VARCHAR(40) | Yes | Defaults to recorded. CHECK and PHP enum for the six states below |
| created_by | BIGINT | Yes | users.id set from the actor |
| approved_by | BIGINT | No | users.id set by approval |
| journal_entry_id | BIGINT | No | journal_entries.id in the clinic, reserved for controlled journal integration |
| created_at | TIMESTAMPTZ | Yes | Set once by the server |
| title (review) | VARCHAR(180) | Yes | Trimmed, nonblank |
| account_id (review) | BIGINT | No | Active, unarchived chart_of_accounts.id in the clinic with account_class = expense |
| deleted_at (lifecycle) | TIMESTAMPTZ | No | Laravel SoftDeletes |

Use restrictive composite foreign keys on (clinic_id, reference) for branch, category, supplier, journal and account. Add unique (clinic_id, id) for future documents, payments and allocations, unique (clinic_id, expense_no), indexes covering all foreign keys and a clinic/branch/date listing index. Keep financial and actor fields under server control where indicated. Prevent physical deletion.

## Proposed actions and permissions

| Action | From | To | Rule |
| --- | --- | --- | --- |
| Record | New | recorded | No payment or journal posting |
| Edit | recorded | recorded | Validate all links, including access to both branches if reassigned |
| Approve | recorded | approved | Capture approver and recheck amount, currency and references |
| Reject | recorded | rejected | Require a reason |
| Void | recorded or approved | void | Require a reason and refuse if a payment or journal is linked |
| Apply payment | approved or partly_paid | partly_paid or paid | Future expense payment service only. Derive status from the settled total and reject overpayment |

Reject every other move and direct status writes. Paid, rejected and void are terminal for this workflow. No manual mark-paid button. Archive only unlinked recorded or rejected rows after dependency, retention and protected-code checks. Restore to the original state only after reauthorization and fresh conflict, eligibility and reference checks.

- Propose default-deny branch permissions `clinic.expenses.view`, `.create`, `.update`, `.approve` (approve/reject) and `.void`. Use update for archive/restore. No automatic role grants. Scope every lookup, list and write to the authenticated clinic and permitted branches.
- Validate with form requests and use locked transactions. Audit changes with the actor, branch, category, account, amount, currency, rounding, prior and new state and applicable reason. No budget table or budget link was found. Propose recording this spending context and marking the budget check unavailable. A budget limit check would need an approved source.
- One React workflow for Staff & Clinical with named actions, search, filters, sorting, pagination, English, Dari and Pashto, RTL checks, validation, empty, loading and denied states.
- Verify in-memory SQLite migrations and constraints, audit, duplicate numbers, tenant and branch isolation, cross-clinic links, rounding, invalid moves, archive/restore and UI behavior. Review the diff and results with the owner before closure.

## Evidence and owner decision

On 26 December the existing ExpenseCategoryTest, SupplierTest, RecurringExpenseTest and ChartOfAccountsSchemaTest passed on in-memory SQLite (33 tests, 717 assertions). This baseline covered adjacent features only.

The owner approved the inspection, all 15 definitions, both review additions, soft deletion, constraints, actions, permissions and proposed budget audit scope. This approval does not sign off other tables, grant roles, apply persistent migrations or close table 139.

### Micro-checkpoint tracker

- [x] 01 Inspect
- [x] 02 Approve schema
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
- [x] 19 Delete / restore
- [x] 20 Localization
- 21 Exports — N/A under the approved scope because no export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Implementation and review | 27 December 2026

| Checkpoints | Evidence and scope |
| --- | --- |
| 03–05 | [Additive migration](../../database/migrations/finance/2026_12_27_010000_create_expenses_table.php), [model](../../app/Models/Finance/Expense.php), [enum](../../app/Enums/ExpenseStatus.php), factory and opt-in local/testing SQLite seeder. Eighteen columns, five composite tenant references, reserved numbers, state guards and no hard delete. |
| 06–10 | [Request](../../app/Http/Requests/ExpenseRequest.php), [policy](../../app/Policies/ExpensePolicy.php), [service](../../app/Services/Finance/Expenses.php), [routes](../../routes/expenses.php) and five default-deny permissions. Every action requires branch view and its specific permission. A request outside the permitted branches is denied or returns 404 for a hidden row. A failed audit rolls back the expense. |
| 11–16 | [Controller](../../app/Http/Controllers/Clinic/Finance/ExpenseController.php) and [React page](../../resources/js/pages/clinic/expenses/index.tsx) at `/clinic/{clinic}/expenses`. Number/title search, date/number/title/amount sort, branch/category/status filters, 20 per page, named actions and localized denied, validation, loading and empty states. |
| 17–19 | Create, edit, approve, reject, void, archive and restore. The expense number stays fixed after creation to preserve protected numbers. [Retention configuration](../../config/expenses.php) starts empty. Reasons are audited for rejection and voiding. A linked journal blocks changes. |
| 20 | English source labels and Dari/Pashto dictionaries. Browser direction and layout checked. Native-language review remains outstanding. |
| 22–23 | [Backend tests](../../tests/Feature/ExpenseTest.php), [frontend tests](../../tests/frontend/expenses.test.tsx) and browser results below. Accepted within the tested scope. |
| 24 | Owner signed off on 27 December 2026. Work stopped at table 139. |

### Results

- In-memory SQLite with the existing chart migration and the workspace journal migration passed 52 tests and 1,200 assertions across ExpenseTest (10 tests), ExpenseCategoryTest, RecurringExpenseTest, SupplierTest, ChartOfAccountsSchemaTest and JournalEntryTest. Includes tenant/branch denials, journal links, duplicate numbers, decimal rounding, invalid states, retention/dependency checks, archive/restore and rollback on audit failure.
- Vite+ passed 22 component tests across expenses (6 tests), recurring expenses, expense categories and journal entries. TypeScript and the production build passed. Pint and PHPStan passed on the 12 table-specific PHP files. Reviewed the additions to the shared files and ran `git diff --check`. The full project suites were not run for this review.
- Headless Edge used rendered Inertia responses and built assets from a disposable in-memory fixture. English at 1280 px and Dari/Pashto at 375 px passed the list, open edit, enter create fields, open rejection reason, direction, page width and console checks. Browser writes were not submitted. HTTP tests covered writes. The temporary fixture and HTML were removed.

### Remaining limits and decisions

- Development SQLite still lacked `journal_entries`, `chart_of_accounts` and `expenses` at the final read-only check. Confirm parent acceptance and apply those parents before deploying expenses. The journal migration is a separate work in progress in this workspace. PostgreSQL was not tested.
- No development data, grants or permissions were changed. No commit was made. Existing unrelated changes, including the missing `lang/en.json`, were left alone. English text uses the existing source-key fallback.
- Recording and approval never pay or post an expense. The settlement service must later enable payment transitions with total checks. There is no budget source. The signed audit records the spending context, currency, rounding and unavailable budget check.

## Build acceptance | 27 December 2026

The project owner wrote **“Accept build”** and accepted checkpoints 03–20 and 22–23 on the evidence above.

The read-only development SQLite check at acceptance confirmed that `journal_entries`, `chart_of_accounts` and `expenses` are still absent. This decision covers the tested build only. Parent approvals, deployment and role grants remain separate.

## Final owner sign-off | 27 December 2026

The project owner wrote **“Close table 139”**. Checkpoint 24 is accepted. All 23 applicable checkpoints are complete. Checkpoint 21 is N/A because the approved scope excluded exports.

This closes table 139 within the verified scope described above. Deployment remains pending parent approval and migration. No database changes or role grants were made at closure. Table 140 (`expense_documents`) was not started.

## Development database write | 27 December 2026

The owner replied **"Back up and apply"**. Backup: `database/backups/database-before-139-140-expenses-20261227-090628.sqlite` (integrity ok). Rehearsed on a copy, then applied only `chart_of_accounts` (table 116), `expenses` and `expense_documents`.

After: integrity ok, 0 foreign key errors, tables 170 to 173, migrations 176 to 179, all three new tables empty. No permission sync and no role grants. Applying the `chart_of_accounts` migration does not sign off table 116.

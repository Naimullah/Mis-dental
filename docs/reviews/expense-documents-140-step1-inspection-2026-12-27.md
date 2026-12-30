# Table 140 `expense_documents` | SQLite closure and verification

R2.3 · S10 Finance, journals, payroll and commissions · Size S · Working day 240 · Mutable

**Closed for SQLite on 27 December 2026.** The owner approved the inspection and implementation with “Approve as recommended”. The build acceptance and final sign-off are recorded below.

## Inspection before implementation | 27 December 2026

- **New app.** No dedicated migration, model, route, controller, service, policy, form request, permission, page, factory, seeder or test was found. [Expenses::checkDependencies](../../app/Services/Finance/Expenses.php#L198) already checks document links by clinic and expense before archive or restore. It counts archived links too. Keep this guard. No other table is listed as depending on expense documents.
- **Legacy.** Searches in `D:\dental\dentalMIS` found no matching migration, implementation or equivalent expense attachment table. Read-only schema checks of `database/database.sqlite` (11 tables) and `database/p03_dev.sqlite` (47 tables) found no match. There are no legacy fields to list or map. The legacy RBAC seeder defines permissions for expenses only.
- **Reference material.** The v5.1 data dictionary, S10.10, matches the seven proposed definitions below and flags `storage_key` as sensitive. The sample entries include Contract, Invoice and Receipt. The dictionary supplies no fixed list of types.
- **Existing upload pattern.** [EmployeeDocuments](../../app/Services/Clinics/EmployeeDocuments.php) and its [request](../../app/Http/Requests/SaveEmployeeDocumentRequest.php) show private storage, content checks, a random file identifier, cleanup on failure and audited downloads. Use the expense branch policy for access. The local PHP CLI reports a 2 MB upload limit and an 8 MB post limit.

## Parent sign-offs and deployment

| Parent | Sign-off evidence | Development SQLite on 27 December |
| --- | --- | --- |
| `clinics` | [Owner sign-off, 5 December](../../P05-module-review.md#L345) | Present |
| `expenses` | [Table 139 closed, 27 December](expenses-139-step1-inspection-2026-12-26.md#final-owner-sign-off--27-december-2026). Its [migration](../../database/migrations/finance/2026_12_27_010000_create_expenses_table.php#L40) defines unique (clinic_id, id). | Absent |
| `users` | [SQLite sign-off recorded](Dental-MIS-v5.1-CRUD-inspection.md#L745) | Present |

All three direct parents have recorded acceptance within the verified scope. The read-only check found `journal_entries` present and `chart_of_accounts`, `expenses` and `expense_documents` absent. Before deployment, confirm the chart-of-accounts approval and apply its migration, then expenses, then expense documents. The parent migrations are available for in-memory SQLite testing. No development database changes are part of this proposal.

## Definitions for approval

All seven proposed columns are required.

| Column | Type | Rule |
| --- | --- | --- |
| `id` | BIGINT identity | Primary key |
| `clinic_id` | BIGINT | FK to clinics.id from the authorized expense |
| `expense_id` | BIGINT | Composite FK (clinic_id, expense_id) to expenses(clinic_id, id) |
| `document_type` | VARCHAR(40) | Proposed CHECK and PHP enum for receipt, invoice, contract and other |
| `storage_key` | VARCHAR(500) | Unique, immutable, random and server-generated. Sensitive. |
| `uploaded_by` | BIGINT | FK to users.id from the signed-in actor |
| `created_at` | TIMESTAMPTZ | Server timestamp set once |

Add nullable `deleted_at TIMESTAMPTZ` for SoftDeletes. Use restrictive foreign keys, indexes covering clinic, expense and uploader, and an index for each expense's chronological list. Block hard deletion and changes to identity, parent, file key, uploader and creation time. No additional file metadata columns are proposed.

## Recommended behavior for approval

1. **Access.** Default-deny `clinic.expense_documents.view`, `.create` and `.update`. Require [expense view](../../app/Policies/ExpensePolicy.php) and document view in the expense's current branch. Create allows upload. Update allows changing type, archiving and restoring. View allows listing and downloading active files. Deny cross-clinic and unauthorized branch access on every operation. No automatic grants.
2. **Files.** Accept PDF, JPEG and PNG up to 2 MB, checking extension and detected content. Keep files on private storage. Reject client-supplied keys. Use document IDs for authorized downloads and generate a safe filename. Never expose the storage key in responses, URLs, logs, exception details, audit values or exports. Do not retain the original filename.
3. **Lifecycle.** Allow uploads and type corrections on non-archived expenses without changing their financial state. A replacement is a new upload. Archive retains the file. Check dependencies, retention holds and protected expense numbers. Restore requires fresh authorization, a valid parent, the retained file and conflict checks. Preserve table 139's restriction on archiving an expense with any document history.
4. **Transactions and audit.** Lock the scoped expense, validate links and record each mutation with its audit event in one transaction. Remove newly uploaded files if saving fails. Audit downloads. Include IDs and type changes only, with no file content, key or original name.
5. **Screen.** Add a Documents link on authorized expense rows and a per-expense React page with upload, download, change type, archive and restore. Search by document type or uploader, filter by type and archive state, sort by date or type, paginate 20 per page. English, Dari and Pashto with RTL, loading, empty, validation and denied states.
6. **Verification.** Add a factory and opt-in local/test seeder with a synthetic private file. Test in-memory SQLite migration and constraints, audit and rollback, failed-file cleanup, tenant and branch isolation, denied downloads, key confidentiality, lifecycle checks and localized UI.

## Owner decision and checkpoints

The owner accepted the inspection, seven definitions, nullable deletion timestamp, constraints, document types, upload limits, access and lifecycle rules above. Approval covers implementation and isolated tests only. Persistent migration, permission sync, role grants and closure remain separate.

### Micro-checkpoint tracker

The 27 December build acceptance and closure below cover all 23 applicable checkpoints within the recorded SQLite scope.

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
- 21 Exports — N/A because the approved scope excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Build check and acceptance | 27 December 2026

- Tests: `ExpenseDocumentTest` and `ExpenseTest` 28 passed; expense frontend tests 19 passed. Full server suite with this code: 2010 tests, 2005 passed, 4 skipped, 1 unrelated failure that passed when rerun alone.
- Pint, PHPStan and `tsc` passed for this table's code. The code was reviewed; nothing blocking was found.
- **Not checked in a browser** in this review.
- The owner replied **"Accept build"**. This does not close the table, and does not cover a development database write, role grant or commit.

## Development database write | 27 December 2026

The owner replied **"Back up and apply"**. Backup: `database/backups/database-before-139-140-expenses-20261227-090628.sqlite` (integrity ok). Rehearsed on a copy, then applied only `chart_of_accounts` (table 116), `expenses` and `expense_documents`.

After: integrity ok, 0 foreign key errors, tables 170 to 173, migrations 176 to 179, all three new tables empty. No permission sync and no role grants. Applying the `chart_of_accounts` migration does not sign off table 116.

## Closure | 27 December 2026

The owner replied **"Close table 140"**. This closed the verified SQLite scope with the following items carried forward.

| Carried forward | Where it is done |
| --- | --- |
| Document permissions and role grants | Completed 29 December for `clinic_admin`, including the required expense view permission |
| Browser check, including right-to-left layout | Completed 29 December with isolated fixtures |
| Native review of the Dari and Pashto text | Language review |
| PostgreSQL guards written but not run | When a test server exists |
| Temporary browser test and three fixture pages | Removed 29 December |

The implementation and sign-off record were subsequently committed in `0c01474`.

## Follow-up verification | 29 December 2026

- All 18 frontend tests passed across [expense documents](../../tests/frontend/expense-documents.test.tsx), expenses and employee documents.
- [Expense document tests](../../tests/Feature/ExpenseDocumentTest.php) and [expense tests](../../tests/Feature/ExpenseTest.php) passed on in-memory SQLite (19 tests, 568 assertions). They cover upload validation, permission boundaries, cross-clinic and cross-branch denials, confidential storage keys, failure cleanup, signed audit records, retention and restore checks, and localized search.
- The browser fixture passed 36 assertions across the three rendered Inertia responses. Headless Edge checked the built [documents page](../../resources/js/pages/clinic/expenses/documents.tsx) in English at 1280 px and Dari and Pashto at 375 px. The list, type selector, localized contract label, file selection, search input, text direction and horizontal fit passed without console errors. The browser used synthetic data. HTTP tests covered writes and downloads. All four temporary fixture files were removed.
- A read-only development SQLite check found `journal_entries`, `chart_of_accounts`, `expenses` and `expense_documents` present. The document table had zero foreign-key violations. At this point the expense and document permissions were still absent.

## Permission synchronization and role grants | 29 December 2026

The owner requested “Permission synchronization and role grants”. The [configured role matrix](../../config/role-permission-matrix.php) selected only the shared `clinic_admin` role for these four permissions. The parent expense view permission is required for all three document actions.

| Permission | ID | Role |
| --- | --- | --- |
| `clinic.expense_documents.view` | 444 | clinic_admin |
| `clinic.expense_documents.create` | 445 | clinic_admin |
| `clinic.expense_documents.update` | 446 | clinic_admin |
| `clinic.expenses.view` | 447 | clinic_admin |

Verified backup `database/backups/database-before-140-expense-document-permissions-20261229-083047.sqlite`. Rehearsed on a copy, then applied the four exact codes in one local SQLite transaction through PermissionCatalog and RolePermissionMatrixSync. Permissions increased from 443 to 447 and grants from 776 to 780. The eight signed audit records and 12 change records verified. Both administrator memberships across two clinics passed the view, create and update policy checks in their assigned branches.

After commit, SQLite integrity was OK with zero foreign-key errors. Comparison with the backup confirmed four additions, no earlier permissions changed or removed, and no grants revoked or added to other roles. Expense and document counts stayed at zero. Eighteen permissions outside this request remained pending, including expense creation, editing, approval and voiding. No role matrix or application code changed for this grant.

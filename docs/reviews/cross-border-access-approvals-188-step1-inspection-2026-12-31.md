# 188 cross_border_access_approvals | Step 1 inspection | 31 December 2026

Sheet: R3.2 · T04 Branch memberships, roles & patient grant authority · size M (2 days, working days 347–348) · Association / access lifecycle. Needs: `clinics`, `countries`, `users`. Used later by: `patient_branch_requests`. Next table: 189 `notification_templates`.

Status: **Accepted and closed on SQLite, 31 December 2026.** The sections up to "Questions for you" describe the state at inspection.

## What exists

Committed (17 December, commit `5f1b52b`, first added 30 November). No written record or sign-off for this table was found in `docs/`.

- [Migration](../../database/migrations/patients/2026_11_30_110000_create_cross_border_access_approvals_table.php): 12 columns, checks and triggers (starts pending, not editable, no self-approval, no overlapping approved windows, never deleted). It is applied to the development database: 0 rows, three permissions present.
- [Model](../../app/Models/CrossBorderAccess/CrossBorderAccessApproval.php), [service](../../app/Services/Clinics/CrossBorderApprovals.php) (transaction and signed audit), [list query](../../app/Services/Clinics/CrossBorderApprovalQuery.php) (search, filters, sorting, pagination), [controller](../../app/Http/Controllers/Platform/CrossBorderAccess/CrossBorderApprovalController.php), [request](../../app/Http/Requests/SubmitCrossBorderApprovalRequest.php), routes in `routes/clinics.php`.
- [React screen](../../resources/js/pages/platform/tenants/clinics/cross-border-approvals/index.tsx). All 46 checked strings have Dari and Pashto entries.
- Default deny: an approval records a decision and enables no sharing.
- Tests today: **5 PHP tests (112 assertions) and 3 frontend tests pass.**

## Dependencies

| Parent | Development rows | Written SQLite sign-off |
|---|---:|---|
| `clinics` | 2 | Yes, 5 December |
| `countries` | 249 | Yes, 6 December |
| `users` | 11 | Yes |

`patient_branch_requests` does not exist yet.

## Legacy check

**No matching legacy table, so there are no fields to list.** Searched the PHP, Markdown and React files and the local database files of `D:\dental\dentalMIS`. External databases were not inspected.

## Sheet compared with what exists

| Sheet | Existing | Recommendation |
|---|---|---|
| `purpose` VARCHAR(40) | VARCHAR(500) | Keep 500. The design catalog says 220; narrowing is not additive |
| `legal_basis_ref` VARCHAR(40) | VARCHAR(160) | Keep 160 (catalog 200) |
| `approval_status` VARCHAR(40) | VARCHAR(20), pending / approved / denied / revoked | Keep |
| `valid_to` optional | Required | Keep required: no open-ended approvals |
| 10 columns | 12: adds `requested_by`, `created_at` | Keep: `requested_by` enforces "someone else decides" |
| Indexes on clinic, source, destination, approver | Composite (clinic, source, destination, valid_from); (clinic, status); requester; approver | Add the two country indexes |
| Permissions view, create, update | view, submit, decide; a request is never edited | Keep: submit is create, decide is update |
| Used by Tenant / Clinic Admin | Platform roles only, under Platform → Clinics | See question 3 |
| Policy | Gates in `AppServiceProvider` | Keep; same default deny |
| Model, factory, seed data | No factory, no seeder | Add both |
| Loading state | Submit button disables; the list shows none | Add one |
| Audit for each change | Built; no test that an audit failure rolls back | Add the test |

## Proposed additive changes (only after approval)

1. A factory and a synthetic local/testing seeder that creates one pending request through the service. Nothing is seeded as approved.
2. One new migration with indexes on `source_country_code` and `destination_country_code`.
3. A loading state on the list, with its Dari and Pashto text.
4. Tests: factory and seeder, audit rollback, the new indexes, loading state.

No column, permission, role or data change.

## Questions for you

1. **Columns.** Accept the 12 existing columns and their lengths as the definitions, instead of the sheet's 10? *Recommended: yes.*
2. **Changes.** Approve the four additive changes above? *Recommended: yes.*
3. **Who uses it.** Keep it platform-only for now? *Recommended: yes. Clinic admin access would change who sees and decides cross-border transfers and needs a legal and residency policy first. The alternative is view-only access for a clinic admin to their own clinic's records.*
4. **Restore and delete.** Keep records permanent, with revoke as the only withdrawal? *Recommended: yes.*

Reply "Approve 188 as recommended" or give changes.

## Written approval, 31 December 2026

The owner replied **"Approve 188"**, taken as approval of all four recommendations above.

## Build and test results

**Added** (nothing committed): a [factory](../../database/factories/CrossBorderAccess/CrossBorderAccessApprovalFactory.php), a [demo seeder](../../database/seeders/Clinics/DemoCrossBorderApprovalSeeder.php) listed in `DemoDataSeeder`, a [migration](../../database/migrations/patients/2026_12_31_235900_index_cross_border_approval_countries.php) with the two country indexes, a loading state on the list (existing "Loading…" translation), four PHP tests and [one frontend test](../../tests/frontend/cross-border-approvals-loading.test.tsx). The model gained only the factory trait. No column, permission, role or data change.

The demo seeder needs a configured platform owner and active AF and PK countries, and submits one pending request per demo clinic.

| Check | Result |
|---|---|
| PHP, `CrossBorderApprovalTest\|PermissionCatalog\|ClinicTest` | 28 of 28 pass, 501 assertions (in-memory SQLite) |
| PHP, full suite | Still running at close; not part of the accepted evidence. It finished later and was invalid: 2,439 tests, 98 passed, 2,341 errors, all `VIEW_NOTIFICATION_TEMPLATES` undefined while table 189 was being written in this folder |
| Vitest, full | 892 of 893. The failure is `master-data-pages.test.tsx` "offers translations only with the translation permission" (identity document types), already recorded |
| TypeScript, Pint, PHPStan (table 188 app and database files), Git whitespace | pass. PHPStan still reports untyped properties and return types in the existing test file |

**Not verified:** the screen in a real browser (including right to left); PostgreSQL; native review of Dari and Pashto. The development database was not touched: the new index migration and demo seeding need a backup and your word.

## Close recorded on 31 December 2026

The owner wrote **"Accept and close 188 on SQLite"**. Checkpoints 03 to 18, 20 and 22 to 24 are accepted on the results above; 19 and 21 are N/A for the reasons below. PostgreSQL was not built or run for this close. Table 188 `cross_border_access_approvals` is closed. Table 189 was not opened by this session.

**Carried forward:** no clean full PHP run yet; the one identity-document-types frontend failure; no real-browser check; native review of Dari and Pashto; the development database needs a backup and your word before the index migration and demo seeding; committed afterwards on your word, with only this table's two lines in `DemoDataSeeder`.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update (decisions; requests are never edited) | [x] 19 Delete / restore (N/A: records are permanent, revoke withdraws) | [x] 20 Localization
[x] 21 Exports (N/A: none asked) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

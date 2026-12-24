# 067 document_numbering_policies | Step 1 inspection | 17 December 2026

Sheet: R1.5, T07 Finance masters and compensation configuration, size M, **mutable** lifecycle (soft delete, with dependency and conflict checks). Needs clinic_branches, clinics. Used later by `document_number_sequences` (068). The owner added: "with seeder in new sessions" (see open question 8).

## Findings

**New app.** There is no migration, model, route, service, page, factory or seeder for `document_numbering_policies`. The only mentions are in my own notes. Related, already built:
- Two hard-wired per-clinic counters, `patient_number_sequences` (`PT-000001`) and `appointment_number_sequences` (`AP-000001`), each with an allocator service that needs an open transaction. They are **not** configured by this table and I propose to leave them as they are. The new policy table is for the finance documents that come later.
- No finance documents exist yet (no invoice, receipt, quotation or payment table), so the list of document types below is a decision, not something to copy.
- `clinic_branches` has unique (`clinic_id`, `id`) for composite keys; branch authorization is `BranchMembershipAccess` and the `branch.permission:` middleware; there is also a clinic-level `clinic.permission:` middleware that accepts a grant at any branch.

**Legacy app (`D:\dental\dentalMIS`).** No table, migration, model or page for document numbering, invoice or receipt numbers. There are no legacy fields to carry over.

**Signed-off dependencies.** `clinics` and `clinic_branches` exist and have been used by every table since; their sign-off predates this session and is not in `docs/reviews`, so **please confirm they count as signed off**.

**Points where the sheet needs a decision.**
1. **`branch_id` is optional.** I read an empty branch as a clinic-wide default and a branch value as an override for that branch. SQLite treats empty values as distinct in a unique key, so the "one policy per scope" rule needs an expression index.
2. **`prefix` and `reset_period` are VARCHAR(160)** in the sheet, which looks like a generic default. Printed numbers need short, safe prefixes, and `reset_period` needs a closed list.
3. **Monthly reset would collide.** The sheet has `include_year` but no month. A monthly reset without the month in the number would repeat numbers inside one year. Proposed: `never` and `yearly` only; `yearly` requires `include_year`.
4. **Clinic-wide policies against branch-scoped permissions.** Every branch screen is branch-scoped, but a clinic-wide policy belongs to no branch.
5. **"No retroactive renumbering".** This table issues no numbers (068 does), so the rule has to be enforced as a lock once a number exists.

## Proposal (the 9 sheet columns plus `deleted_at`; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, restrictive key to `clinics` |
| `branch_id` | BIGINT | optional (empty = whole clinic); composite restrictive key (`clinic_id`, `branch_id`) to `clinic_branches` |
| `document_type` | VARCHAR(40) | required, one of a fixed list (decision B) |
| `prefix` | VARCHAR(20) (sheet: 160) | required, capital letters, digits and hyphens, starts with a letter or digit |
| `include_year` | BOOLEAN | required |
| `number_width` | SMALLINT | required, 3 to 12 |
| `reset_period` | VARCHAR(20) (sheet: 160) | required, `never` or `yearly` |
| `is_active` | BOOLEAN | required |
| `deleted_at` | DATETIME | added for the mutable lifecycle, with `created_at` and `updated_at` |

Keys, indexes, checks, triggers:
- Unique (`clinic_id`, `id`) for the composite key of 068; index (`clinic_id`, `branch_id`); index (`clinic_id`, `document_type`).
- **Unique scope:** among non-archived rows, one policy per (`clinic_id`, `document_type`, branch or "whole clinic"), whether active or not, so turning a policy on or off never conflicts; restoring an archived policy is refused when it would clash.
- Checks: the type list; the prefix pattern; width 3 to 12; reset value; `yearly` needs `include_year`; boolean integers; archived only when inactive.
- Triggers (this table only): clinic, branch scope and document type are fixed after creation; no hard delete; an archived policy cannot be edited. The migration runs on in-memory SQLite and refuses other drivers, like 062 to 066.

## Decisions I recommend (A to N)

- **A. Columns:** as above, with the shorter `prefix` (20) and `reset_period` (20) instead of 160.
- **B. Document types (fixed list):** `invoice`, `receipt`, `credit_note`, `refund`, `payment`, `quotation`. A new type needs a migration, because a type is something the code issues. `patient` and `appointment` numbers stay as they are and are not policy types.
- **C. Reset:** `never` or `yearly`; `yearly` requires `include_year`. No monthly reset.
- **D. Scope:** branch empty = clinic default; a branch row overrides the default for that branch. Choosing which policy applies to a document (branch first, then clinic default) belongs to the 068 allocator.
- **E. Immutable after creation:** clinic, branch and document type (changing the scope would turn it into a different policy). Editable: prefix, include year, width, reset period.
- **F. No retroactive renumbering:** documents keep the number stored on them. The service refuses to change prefix, include year, width or reset period once 068 holds a counter for the policy (it checks the table when it exists and **fails closed** on an unexpected shape); turning it on or off is still allowed. Until 068 exists nothing can be locked and nothing is issued.
- **G. Lifecycle:** created **inactive**; activate and deactivate are their own buttons; archive only when inactive and no later table references it (guard on `document_number_sequences`, fail closed); restore returns it inactive after checking the unique scope.
- **H. Permissions** (branch-scoped, default deny): `clinic.document_numbering_policies.view` (Low); `.create`, `.update`, `.archive`, `.restore` (High). Routes under `clinics/{clinic}/branches/{branch}/document-numbering-policies`; the list shows that branch's policies and the clinic-wide ones. **Creating or changing a clinic-wide policy needs the permission at the clinic's main branch** (so a branch-only user cannot change rules for the whole clinic); a branch policy needs it at that branch.
- **I. Audit events:** created, updated, activated, deactivated, archived, restored; ids, document type, prefix, year flag, width and reset period only (nothing sensitive in this table).
- **J. Screen:** list with search (prefix or type), type, scope (whole clinic or branch), status (all, active, inactive, archived), sorting, paging; a form with a live example number such as `INV-2026-000001`; named buttons for activate, deactivate, archive and restore; Dari and Pashto strings (machine-drafted, for native review); right to left; empty, loading, validation and access-denied states.
- **K. Seeder (demo, local and testing only):** for each demo clinic, clinic-wide policies for invoice (`INV`, year, width 6, yearly), receipt (`RCT`, year, width 6, yearly), credit note (`CN`, no year, width 5, never), plus one branch override for the main branch (`KB-INV` or `HR-INV` style prefix by clinic, year, width 6, yearly) and one inactive quotation policy. Idempotent by clinic, type and scope including archived rows, signed console audit per insert, rolls back if audit storage fails, refuses outside local and testing, wired into `DemoDataSeeder`.
- **L. PostgreSQL:** not built; SQLite triggers, as for 064 to 066. I will ask for the waiver at close.
- **M. Timestamps:** policies keep `created_at` and `updated_at` like other mutable masters.
- **N. Used later:** 068 will reference (`clinic_id`, `id`); the unique key is created now so 068 is additive.

## Open questions for you
1. Approve the shorter `prefix` and `reset_period` columns, and `deleted_at`, `created_at`, `updated_at` as additions? (A, M)
2. Approve the fixed document type list in B, or give me the list?
3. Approve `never` and `yearly` only, with `yearly` requiring the year? (C)
4. Approve clinic scope = empty branch, branch override, and the unique-scope rule? (D)
5. Approve locking prefix, year, width and reset once a counter exists, enforced by a check on 068's table (fail closed)? (F)
6. Approve the main-branch rule for clinic-wide policies? (H)
7. Confirm `clinics` and `clinic_branches` count as signed off.
8. **"With seeder in new sessions":** I read this as "include the demo seeder, as for every table". If you meant that the work should run in new sessions, tell me and I will propose them.

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to N and questions 1 to 8 are approved as written (shorter prefix and reset columns, fixed document types, never and yearly resets, branch scope with the unique-scope rule, lock after a counter exists, main-branch rule for clinic-wide policies, `clinics` and `clinic_branches` count as signed off, and the demo seeder is included). PostgreSQL (L) is part of the approved recommendation; the waiver is still confirmed at close.

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 Migration, 04 Model and 05 DB integrity.

## Step 3 evidence | 17 December 2026

Built (additive only; nothing outside 067 changed except the seeder list):
- [Migration](../../database/migrations/2026_12_17_120000_create_document_numbering_policies_table.php): the 9 sheet columns plus `created_at`, `updated_at`, `deleted_at`; `prefix` and `reset_period` at 20 (approved A). Checks: document type list, prefix pattern (capital letters, digits, hyphens, starts with a letter or digit, 1 to 20), width 3 to 12, reset never or yearly, **yearly needs the year**, booleans stored as 0 or 1, archived only when inactive. Keys: restrictive key to `clinics`; composite restrictive key (`clinic_id`, `branch_id`) to `clinic_branches` (an empty branch means the whole clinic); unique (`clinic_id`, `id`) for 068. Indexes: (`clinic_id`, `branch_id`), (`clinic_id`, `document_type`), and the partial unique scope index (`clinic_id`, `document_type`, branch or whole clinic) over non-archived rows. Triggers: clinic, branch, document type, id and created time are fixed; an archived policy cannot be edited or activated; no hard delete. Refuses PostgreSQL. `down()` refuses when rows exist.
- Enums [DocumentType](../../app/Enums/DocumentType.php) (6 types) and [NumberResetPeriod](../../app/Enums/NumberResetPeriod.php); [model](../../app/Models/DocumentNumberingPolicies/DocumentNumberingPolicy.php) with soft delete, casts, relations, a `visibleAt(clinic, branch)` scope (its own policies plus clinic-wide ones) and a `format()` helper that previews a number such as `INV-2026-000007`; [factory](../../database/factories/DocumentNumberingPolicies/DocumentNumberingPolicyFactory.php).
- [Demo seeder](../../database/seeders/DocumentNumberingPolicies/DemoDocumentNumberingPolicySeeder.php), wired into `DemoDataSeeder`: per demo clinic 4 clinic-wide policies (invoice, receipt, credit note active; quotation inactive) and 1 active main-branch invoice override (`KB-INV` or `HR-INV`) = 5 per clinic, 10 in total. Local and testing only, idempotent including archived rows, signed console audit per insert, rolls back when audit storage fails.

Evidence:
- [DocumentNumberingPolicySchemaTest](../../tests/Feature/DocumentNumberingPolicySchemaTest.php): 9 tests, 94 assertions pass: columns and indexes on in-memory SQLite; other-clinic and missing keys rejected, restrictive deletes; 16 invalid and 6 boundary-valid field cases; one policy per scope (even inactive) and a restore that would clash is refused; identity fixed and archived rows frozen; model scope, casts and number preview; seeder idempotent, audited and free of text, does not recreate an archived policy, and rolls back on a failed audit. With the 065 and 066 schema tests and the demo-data tests: 27 tests, 549 assertions pass. PHPStan passes on my 5 PHP files; Pint clean.
- Seeder run on a **copy** of the development database (migrations 062 to 067 applied to the copy only): 10 policies and 10 audit rows after two runs, then the copy was deleted. The real `database/database.sqlite` is untouched; migrations 062 to 067, the permission sync and the demo seeders are still Pending there.
- Not yet built (later steps): validation, service, permissions, audit actions beyond the seed, routes, screen. Dari and Pashto strings come at Step 5.

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 12. 13 Sorting, 14 Filtering and 15 Pagination are built and API-tested and get screen evidence at Step 5.

## Step 4 evidence | 17 December 2026

Built:
- **Permissions** (default deny, branch-scoped, registered in the catalog): `clinic.document_numbering_policies.view` (Low); `.create`, `.update`, `.archive`, `.restore` (High). Sidebar flag `can.documentNumberingPoliciesView` added for Step 5.
- **[Request](../../app/Http/Requests/DocumentNumberingPolicies/DocumentNumberingPolicyRequest.php):** create takes type, scope (`clinic` or `branch`) and format; update takes the format only and rejects type, scope and the active flag. Prefix is exactly 1 to 20 capital letters, digits or hyphens starting with a letter or digit (no silent upper-casing), width 3 to 12, reset never or yearly, and **yearly needs the year**.
- **[Service](../../app/Services/DocumentNumberingPolicies/DocumentNumberingPolicyService.php):** one transaction per action; every action needs the view permission and its own permission at the route branch; **clinic-wide policies additionally need the same permission at the clinic's main branch** (no main branch means 403); created inactive; activate and deactivate are the only status changes; archive only when inactive; restore returns inactive after the one-policy-per-scope check, and the database index backs both checks. Once a counter row in the later `document_number_sequences` table references a policy its format is locked and it cannot be archived (switching it off stays allowed); if that table appears with an unknown shape everything is locked (fail closed). Audit: one signed event per action (`document_numbering_policy.created`, `updated`, `activated`, `deactivated`, `archived`, `restored`) with changed fields only (type, prefix, format numbers, scope; no free text), and an audit failure rolls the change back.
- **[Controller](../../app/Http/Controllers/Clinic/DocumentNumberingPolicies/DocumentNumberingPolicyController.php) and [routes](../../routes/document-numbering-policies.php):** `clinics/{clinic}/branches/{branch}/document-numbering-policies` with index (JSON or the Inertia page, `no-store`), store, update, activate, deactivate, archive and restore; no delete route. Listing shows the branch's own policies plus the clinic-wide ones with a number example, filters (search of prefix or type, document type, scope, status including archived), sorting (type, prefix, scope, status, updated), page sizes 10/25/50/100 and invalid values rejected with 422. The page props also report which clinic-wide actions the user may take.

Evidence ([DocumentNumberingPolicyAccessTest](../../tests/Feature/DocumentNumberingPolicyAccessTest.php), 12 tests, 282 assertions, all pass):
- **06 Validation:** 17 bad field cases, yearly without year, duplicate scope, fixed fields rejected on update.
- **07 Service:** full lifecycle; unchanged update writes no audit; lock after a counter exists (other policies' counters do not lock); unknown counter table fails closed; restore refused when the scope was taken meanwhile.
- **08 Authorization:** guest, no membership, sibling branch, other clinic, clinic mismatch in the URL, other branch's and other clinic's policies (404), each action needs its own permission, clinic-wide changes need the main branch, no main branch, no delete route (405).
- **09 Audit:** each action writes one signed event, create records the fields and scope, audit failure rolls back create, update, activate and archive.
- **10 HTTP:** status codes, redirects, 422 errors, `no-store`.
- **11 Listing and 12 Search:** scope isolation, archived view, wildcard-safe search, example numbers. 13 Sorting, 14 Filtering and 15 Pagination are built and API-tested here and get screen evidence at Step 5.
- Related suites run together (permissions, roles, catalog, seeders, appointments, events, numbering): 283 tests, 281 pass; the only failures are the known patient `$permissions` ones. PHPStan passes on the service, controller, request and middleware; Pint clean; `tsc` clean.
- **Not done:** the screen (Step 5), the full-suite run (Step 6), and the page's Inertia test (the page does not exist yet). The development database is unchanged: the permission sync and migrations 062 to 067 are still Pending there.

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 13 to 20. 19 Delete / restore is accepted as archive and restore (policies are never deleted). The Dari and Pashto strings remain machine-drafted and need native-speaker review.

## Step 5 evidence | 17 December 2026

- **Page** [clinic/document-numbering-policies/index.tsx](../../resources/js/pages/clinic/document-numbering-policies/index.tsx): list, form, search and paging in branch context, right to left in Dari and Pashto, with prefixes, numbers and the live example in left-to-right islands. A note states that changing a policy never renumbers documents that already have a number. Each row shows the type, an example number, scope (whole clinic or this branch), restart rule and status, with its own buttons: Edit, Activate or Deactivate, Archive (inactive only, with a confirmation) and Restore (returns inactive). The create form takes type, scope, prefix (typed in capitals), width, restart rule and "include the year", with a **live example** such as `CN-00001`; type and scope cannot be edited afterwards and are never sent on update. Server validation messages show next to the field. Filters: search of prefix or type, document type, applies-to, status including archived, sort, order, page size, reset, previous and next.
- **Hidden, not disabled:** actions the user lacks are not shown, and **clinic-wide rows and the "Whole clinic" option appear only when the server reports the main-branch right** (`clinicWide`). A view-only user sees a read-only notice.
- **States:** empty list, loading with a busy state, server errors, and a plain "no access" message on a 403. A "Document numbering" sidebar link shows with `clinic.document_numbering_policies.view`.
- **Localization:** 27 new strings (including the six document type names) machine-drafted in Dari and Pashto; `lang/en.json` stays `{}`. **They need native-speaker review.** The file format was checked to round-trip first.
- **Tests:** [document-numbering-policies.test.tsx](../../tests/frontend/document-numbering-policies.test.tsx) 7 tests (direction and left-to-right islands, per-state buttons and their addresses, hidden controls including the no-main-branch case, create and edit requests with the live example, server errors, search, reset and paging, empty, loading and denied states). Whole frontend suite: 70 files, 284 tests pass; `tsc --noEmit` clean; `npm run build` succeeds. PHP: a new page test asserts the component, props, abilities, `clinicWide` for a branch user, a main-branch user and a view-only user, the sidebar flag and a 403 for a user without membership; with the other 067 tests and the appointment suites 39 tests, 860 assertions pass. (The first run of the page test failed with "Not a valid Inertia response" while `npm run build` was refreshing the build files; it passed on rerun, so run the build before the page tests.) Pint clean. No ESLint config exists in the repo.
- **Not done:** no browser walkthrough on the real dev server (migrations 062 to 067 and the permission sync are still Pending there).

## Step 6 owner confirmation and acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoint 21 (Exports) is not applicable, for the reason given below, and the test evidence and its mapping to the sheet are accepted (checkpoints 22 and 23), including the stated gaps.

## Step 6 evidence | 17 December 2026

### Full PHP suite (run after all 067 code and tests)
1317 tests, 1303 passed, 14 failed: exactly the 14 known patient failures (`$permissions` in `PatientController::show`: PatientContactHttpTest 4, PatientCommunicationMethodHttpTest 3, PatientBranchAccessHttpTest 3, PatientServiceTest 2, PatientAllergyAccessTest 1, PatientAccessHttpTest 1). No failure comes from numbering policies, appointments, rooms, schedules or permissions. Frontend (Step 5): 70 files, 284 tests pass; `tsc` clean; `npm run build` succeeds; no frontend change since.

### Sheet requirements mapped to tests
| Sheet requirement | Evidence |
|---|---|
| Columns, types, primary key, indexes, runs on in-memory SQLite | DocumentNumberingPolicySchemaTest: columns, indexes, factory |
| Composite tenant key on `branch_id`; linking another clinic's record is rejected | Schema keys test (another clinic's branch, missing branch and clinic, restrictive deletes) |
| Required fields and value rules | Schema field test (16 invalid, 6 boundary-valid cases); Access validation test (17 bad inputs, yearly needs the year) |
| One policy per scope; branch/year scope configurable | Schema scope-index and restore-clash tests; Access duplicate and restore tests; the form's scope, year and reset fields (frontend tests) |
| No retroactive renumbering | Access lock tests: format locked and archive refused once a counter exists, other policies unaffected, unknown counter table fails closed; page note shown |
| Default-deny permissions for view, create and update (plus archive and restore) | Access per-permission test; permission catalog test |
| Form request validation, service with a transaction | Access validation and lifecycle tests; fixed fields rejected on update |
| Audit record for each change | Access lifecycle test (six events, recorded fields) and audit-rollback test |
| Valid create and update succeeds and is audited | Access lifecycle test |
| Another clinic cannot read or change rows; every query limited to clinic and allowed branches | Access scope test (other clinic and sibling branch policies return 404 for every action, URL clinic mismatch) |
| A user without that branch is denied | Access scope test (no membership, sibling branch) |
| Clinic-wide policies need the main-branch right | Access clinic-wide tests (branch user refused, main user allowed, no main branch refused) |
| List, search, pagination, sorting, filtering | Access listing test; frontend tests |
| English, Dari and Pashto labels, right-to-left, validation, empty, loading and access-denied states | document-numbering-policies.test.tsx (7 tests) and the PHP page-props test |
| Seed data | Schema seeder tests (10 rows, idempotent, audited, archived rows kept, rollback) and the run on a copy of the development database |

### Not covered, stated plainly
- PostgreSQL: not built or run (SQLite triggers only), as for 064 to 066. The owner's waiver for this table is still to be stated at close.
- Nothing issues numbers yet, so the "no retroactive renumbering" lock is tested against a stand-in counter table; it must be re-tested when 068 `document_number_sequences` is built (its columns must include `clinic_id` and `policy_id`, otherwise every policy is locked by design).
- No test of two truly simultaneous creates on SQLite (the unique index backs the check).
- The page has not been opened in a live browser against the development database (migrations 062 to 067 and the permission sync are Pending there).
- Dari and Pashto strings are machine-drafted and need native-speaker review.

### 21 Exports: proposed N/A
The sheet lists no export, print or download for numbering policies, and none was built. The table holds only formats (prefix, year flag, width, reset), no patient or financial data, and any later export belongs to settings or audit reporting. **Needs the owner's "Confirm N/A".**

## Step 7 close recorded on 17 December 2026

The owner replied **"Close 067"**. **067 document_numbering_policies is closed.** The PostgreSQL waiver is recorded as in 064 to 070 (SQLite triggers only; the migration refuses other databases); this table's waiver was not asked in those words, so it is recorded on the owner's instruction to close and can be corrected on request. Checkpoint 21 Exports is N/A as confirmed in Step 6. Dari and Pashto strings remain machine-drafted and need native review. The development database still lacks migrations 062 to 070, the permission sync and the seeders (needs a backup and the owner's word). The old-path test failures (101) remain untouched.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Step 2 approved. Step 3 accepted (03 to 05). Step 4 accepted (06 to 12). Step 5 accepted (13 to 20). Step 6 accepted (21 N/A, 22, 23). CLOSED. Next table after this one: 068 document_number_sequences (not opened).

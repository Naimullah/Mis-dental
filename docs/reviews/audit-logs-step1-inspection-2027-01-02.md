# audit_logs (P03.08, old queue 41): Step 1 inspection

2 January 2027. **Accepted and closed on SQLite, 2 January 2027** (see the end of this record). The inspection below was read only.

## Basis

- Committed code `98a1f6c`; no audit file is modified in the working folder.
- `AuditLogTest` and `MasterDataAuditTest`: 16 passed, 161 assertions, in-memory SQLite.
- Development database read only: 2,329 events, 2,005 change rows.
- PostgreSQL was not run. No screen was opened in a browser.
- Replaces the audit_logs part of `P03-module-review.md` where they differ.

## What works

- Append-only: SQLite triggers refuse update, delete and replace on `audit_logs` and `audit_log_changes`.
- `AuditTrail` is the only writer in `app`. Every row and change row carries an HMAC signature.
- Sign-in, failed sign-in, sign-out, MFA events and many refused writes are recorded (the 1 December record says sign-out was not).
- Before-and-after values are stored in `audit_log_changes` (that record says they were not).
- Clinic attribution: the only clinic-account events without `clinic_id` are sign-in (38) and sign-out (27). No orphan `clinic_id` or `actor_id`.
- Platform viewer: permission gate, no-store, encrypted history, search, filters, sort, 25 per page.

## Gaps against the sheet

| # | Gap | Evidence |
|---|---|---|
| G1 | No `branch_id`, no branch key, no branch index | Migration `2026_11_28_050000`; `AuditTrail::record` takes no branch |
| G2 | "Linking another clinic's record is rejected" is not met | Follows from G1; `clinic_id` is not checked either |
| G3 | "A user without that branch is denied" is not met | No branch on events and no clinic viewer |
| G4 | Clinic events can be read nowhere on the timeline screen | Viewer keeps `scope = platform`, so 156 clinic-account events are hidden; no clinic audit route or permission |
| G5 | No component test for the audit page | `tests/frontend` |
| G6 | Change values are not shown in the platform viewer | `audit-logs/index.tsx` |

Smaller notes:

- `scope` is the actor's scope, so a platform user's change to a clinic's data is a platform event with a `clinic_id` (122 rows).
- Sheet index "user_id": the column is `actor_id`, indexed with `scope`.
- No `reason`, `metadata`, IP or old `subject_type` names. The sheet does not ask for them.
- Stored change fields include `email`, `username`, `name` and `patient_id`. I did not check each writer for protected health information.
- `entity_type` history lists on the Role and User pages read the table directly and do not verify signatures.

## Recommendations

- **A. Schema.** Add nullable `branch_id` with `ALTER TABLE ADD COLUMN`, so no rows are rewritten and the table is not rebuilt. On SQLite, a trigger refuses an event whose branch is missing a clinic or belongs to another clinic, and another refuses deleting a branch that has events. On PostgreSQL, a composite foreign key `(clinic_id, branch_id)` to `clinic_branches (clinic_id, id)`, which already has a unique index. Add an index `(scope, clinic_id, branch_id, occurred_at)`.
- **B. Signatures.** Sign `branch_id` only when it is set, so all existing rows still verify. No backfill.
- **C. Supplying the branch.** `record()` takes an optional `branchId`. When it is absent, use the request's `{branch}` route value if it belongs to the event's clinic (45 route files use `{branch}`). Events from other routes, sign-in and console keep it empty.
- **D. Clinic viewer.** Read-only clinic timeline with a new permission `clinic.audit_logs.view`, granted to `clinic_admin` only. A user sees events of branches they belong to; events with no branch need clinic-wide access.
- **E. Platform viewer.** Add a branch column and filter. Keep it platform-scope only.
- **F. Keys on `clinic_id` and `actor_id`.** Add none. The sheet asks for the branch key only, and evidence should not depend on the referenced row.
- **G. Not in this work.** Reason and metadata, reports, change-value display, PostgreSQL run.

## Decisions for the owner

1. Build the clinic viewer (D)? Without it, G3 and G4 stay open. Recommended: yes.
2. Take the branch from the route (C), or only from explicit calls? Recommended: route with explicit override.
3. Should anyone besides `clinic_admin` read the clinic timeline? Recommended: no.

## Risks

- `AuditTrail` is used by almost every module. A mistake there stops writes across the application, so the full suite must pass.
- The development database needs a backup and your word before the migration is applied.
- Other sessions have uncommitted work in `Permission.php` and the role matrix; the new permission would sit beside it.

## Done when

- An event on a branch route stores that branch; another clinic's branch is refused by the database.
- Old rows still verify; update and delete still fail.
- A clinic admin sees only their clinic; a user without the branch is denied.
- New tests, the full suite, type check and frontend tests pass on in-memory SQLite.

## Implementation, 2 January 2027

The owner wrote "Approve audit_logs", approving the recommendations and decisions as recommended. Nothing committed at the time of writing; the development database was not migrated.

- **Schema:** `2027_01_02_000800_add_branch_to_audit_logs.php` adds `branch_id`, the timeline index, and on SQLite three triggers (branch must belong to the event's clinic; an audited branch cannot be deleted or moved). PostgreSQL path: composite foreign key and check, not run. Rollback is refused once any event has a branch.
- **Writer:** `AuditTrail::record()` takes `branchId`, else the request's `{branch}` of the same clinic. The branch is signed only when set, so earlier rows verify unchanged.
- **Clinic timeline:** `GET /clinic/{clinic}/audit-logs`, permission `clinic.audit_logs.view`, administrator role required. Shows clinic-account events of that clinic, in the reader's branches or with no branch. Platform staff actions on the clinic's data are not shown there.
- **Platform timeline:** branch column and filter. Filtering and presentation moved to `AuditLogTimeline`, the page to `components/audit-log-timeline.tsx`.
- **Tests:** `AuditLogBranchTest` (6), `tests/frontend/audit-logs.test.tsx` (2). `AuditLogTest` column count changed from 11 to 12.
- **Not done:** native review of the new Dari and Pashto text, change-value display, Dari in a browser, PostgreSQL.
- **Development database:** the new permission also needs the permission catalog sync there after the migration.

## Test results, 2 January 2027

- **Audit change alone on committed code `98a1f6c`:** selected PHP tests (soft delete, audit, permissions, branches, seeders, navigation) 611 of 612; the one failure, `RolePermissionConcurrencyTest`, passed 3 of 3 rerun alone. Frontend 850 of 851 (old `master-data-pages` "Translations" test). Type check passed.
- **Whole working folder, all writers:** PHP 2,524 of 2,532, 6 skipped, 1 failure and 1 error; frontend 929 of 930. `DemoRoleUsersSeederTest` and the "Translations" test failed before this change. The `SoftDeleteTest` error comes from the uncommitted `2027_01_01_000600` announcement migration and does not occur without it. Later, `MasterDataAuditTest` began failing here while another writer was editing master-data translation files; it passes on the clean copy.
- **Browser (throwaway SQLite, local server):** clinic admin saw their main-branch and clinic-wide events, not the other branch's or platform staff's; Pashto right-to-left correct; platform screen filtered by branch. Dari and Pashto were added for "Branch ID", "Date and time (UTC)", "Entity" and "Integrity".

## Owner acceptance, 2 January 2027

The owner wrote "Accept and close", in answer to "Accept and close audit_logs on SQLite?". The table is closed on the SQLite evidence above.

Not covered: PostgreSQL, native review of the Dari and Pashto text, a Dari browser check, showing before-and-after values, a commit, and any write to the development database. The production asset build in `public/build` was rebuilt for the browser check.

Committed afterwards on the owner's word.

## Local deployment, 2 January 2027

Owner reply: **"Back up and apply"**. Applied only `2027_01_02_000800_add_branch_to_audit_logs` to the development SQLite database.

- **Backup:** `database/backups/database-before-audit-branch-20270102-095248.sqlite`, matched the live database table for table (SHA-256 `cf064f21f9c4c479c239d296d147633710dffdc06ee4ee92e259d773f7ea05e7`).
- **Rehearsal:** same migration on a copy of the backup first; a branch event was recorded there and verified.
- **After:** integrity `ok`, 0 foreign-key violations, 231 migration entries, no existing business row altered, 2,348 audit events with 0 invalid signatures. The login page answers 200.
- **Not done:** the other pending migrations stay pending. The `clinic.audit_logs.view` permission is not in this database, so the clinic timeline is not usable there yet. No screen save was clicked through signed in.

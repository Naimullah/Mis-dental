# 190 patient_branch_requests | Step 1 inspection | 31 December 2026

Sheet: R3.2 · S12 Inter-branch referral and transfer (new proposal) · size L (4 days, working days 350–353) · Association / access lifecycle. Needs: `clinic_branches`, `clinics`, `cross_border_access_approvals`, `patient_branch_access`, `patients`, `users`. Used later by: `patient_branch_request_events`. Next table: 191.

Status: **Accepted and closed on SQLite, 31 December 2026.** The sections up to "Questions for you" describe the state at inspection.

## What exists

**Nothing for this table:** no migration, model, route, service, page or test. It is not in the development database or the design catalog.

**No matching legacy table, so there are no fields to list.** Searched the migrations and source files of `D:\dental\dentalMIS`. Its `patient_branch_access` belongs to table 050. External databases were not inspected.

## Dependencies

| Parent | Development rows | Written SQLite sign-off | Key for a same-clinic foreign key |
|---|---:|---|---|
| `clinics` | — | 5 December | primary key |
| `clinic_branches` | 2 | 7 December | `(clinic_id, id)` present |
| `patients` | 6 | 7 December | `(clinic_id, id)` present |
| `patient_branch_access` | 6 | 12 December | `(clinic_id, id)` present |
| `cross_border_access_approvals` | 0 | 31 December | **`(clinic_id, id)` missing** |
| `users` | — | recorded | primary key |

## What the existing access rules mean for this table

- A branch grant can only be issued for a patient whose **home branch** is the granting branch, by a user holding `clinic.patient_branch_access.grant` at **both** branches. In the role matrix only `clinic_admin` has it.
- A referral grant lasts at most 30 days, cannot be edited, and is never deleted.
- A grant gives access only when the clinic setting "cross-branch patient access" is on. It is off for every clinic in the development database.
- A table 188 approval records a decision and enables no sharing.

## Proposed additive changes

1. New table with the 21 sheet columns, same-clinic composite foreign keys, `UNIQUE (clinic_id, id)`, indexes on the foreign keys, CHECKs for types and states, triggers that block invalid state moves and deletion, and a `down()` that refuses when rows exist.
2. One unique index on `cross_border_access_approvals (clinic_id, id)`.
3. Model, PHP enums, factory, synthetic demo seeder, policy, permissions, form requests, service with audit, routes, a React list with one button per action, Dari and Pashto labels, and tests.

No change to existing columns or to the grant rules. Table 191 is not built.

## Proposed states and allowed moves

| From | Action | To | Who |
|---|---|---|---|
| draft | submit | submitted | source branch |
| draft | cancel | cancelled | source branch |
| submitted | accept | accepted | destination branch |
| submitted | reject | rejected | destination branch |
| submitted | cancel | cancelled | source branch |
| accepted | start | in_progress | destination branch |
| accepted, in_progress | cancel | cancelled | either branch |
| in_progress | complete | completed | destination branch |
| submitted, accepted, in_progress | time passes | expired | system, applied on the next read or action |

Rejected, cancelled, completed and expired are final. Only a draft can be edited.

## Questions for you

1. **States.** Approve the table above? *Recommended: yes.*
2. **Who accepts.** Accepting creates a branch grant. *Recommended: the existing rule stays, so the accepting user needs grant permission at both branches (today, a clinic admin).* The alternative, letting destination staff accept, weakens the grant rule.
3. **Source branch.** *Recommended: it must be the patient's home branch.*
4. **Access.** *Recommended: accept creates a referral grant of up to 30 days, or links one already active. Completing, cancelling or expiry ends only a grant this request created, automatically and with an audit record.*
5. **Transfer.** Does completing a transfer move the patient's home branch? *Recommended: no. Both types share access only; moving the home branch needs its own approval.*
6. **Other countries.** *Recommended: refuse when the two branches are in different countries, even with a table 188 approval, until a legal and residency policy exists. `cross_border_approval_id` stays empty.*
7. **Clinic setting off.** *Recommended: refuse submit and accept with a clear message. Turning the setting on stays your separate decision.*
8. **Values.** *Recommended: `request_type` is `referral` or `transfer`; `purpose` is a fixed list (`consultation`, `treatment`, `second_opinion`, `continued_care`); one open request per patient and destination.*
9. **Reason.** *Recommended: optional, up to 2,000 characters, shown and written only with `clinic.patients.view_sensitive`, never in the audit log.*
10. **Expiry.** *Recommended: a submitted request expires after 14 days; once accepted it expires with its grant.*
11. **Permissions.** New `clinic.patient_branch_requests.view`, `create`, `update` and `review` (accept, reject, start, complete). *Recommended: `clinic_admin` all four; `dentist` view, create, update; `receptionist` and `clinic_sub_admin` view.* `review` is one more than the sheet's three.

Reply "Approve 190 as recommended" or give changes.

## Written approval, 31 December 2026

The owner replied **"Approve 190"**, taken as approval of the states, the additive changes and all 11 recommendations.

## What was built (nothing committed)

- Migrations/code: `2026_12_31_236000_create_patient_branch_requests_table.php` (includes the new key on table 188), three enums, model, factory, demo seeder (drafts only), policy, service, form request, controller, routes, React page `clinic/patients/branch-requests`, "Branch requests" in the patient sidebar, four permissions and the role matrix, Dari and Pashto strings.
- `PatientBranchAccessService` gained one method, `endForRequest`, which revokes the grant a request issued. The grant rules are unchanged.

## Choices made while building (please check)

- Destination staff see a submitted request with the patient's number and name, so they can decide on it. Drafts are visible only to the source branch.
- "Issued by this request" is recognised by the grant having the request's accept time and reviewer; there is no extra column.
- A request is chosen by typing the patient number; there is no patient list.

## Results so far

| Check | Result |
|---|---|
| `PatientBranchRequestTest` (in-memory SQLite) | 14 of 14 passed, before table 191 work began in this folder |
| `patient-branch-requests.test.tsx` | 2 of 2 passed |
| TypeScript, Pint, PHPStan (table 190 files), Git whitespace | passed, before table 191 work began |
| Related PHP tests (branch requests, cross-border, branch access, permissions, patients), after table 191 was added | 135 of 135 passed, 2,641 assertions |
| Vitest, full | 905 of 906. The failure is `master-data-pages.test.tsx` "offers translations only with the translation permission" (identity document types), already recorded |
| TypeScript, after table 191 was added | passed |
| Full PHP suite | invalid: 2,469 tests, 315 passed, 2,154 errors, all `VIEW_NOTIFICATION_DELIVERIES` undefined while another table was being written |
| Screen in the built-in browser, with the owner's approval, on a scratch copy of the database (deleted afterwards) | passed: draft, submit, accept, start and complete; the grant was revoked on completion; Dari right to left; duplicate request refused with a Dari message |

**Concurrent work:** while table 190 was being verified, another writer started table 191 `patient_branch_request_events` in this folder and added it into this table's service, controller and routes.

**Not verified:** Pashto and narrow screens in the browser; PostgreSQL (the migration refuses it); native review of Dari and Pashto. The development database was not touched.

## Close recorded on 31 December 2026

The owner wrote **"Accept and close 190 on SQLite"**. Checkpoints 03 to 18, 20 and 22 to 24 are accepted on the results above; 19 and 21 are N/A for the reasons below. A rerun of the full PHP suite was still running at close and is not part of the accepted evidence. PostgreSQL was not built or run. Table 190 `patient_branch_requests` is closed.

**Run on the committed tree, 31 December 2026:** the staged 190 and 191 files were exported and tested alone. Full PHP suite: 2,365 tests, 2,319 passed, 6 skipped and 40 failed only because the export had no built frontend; with it, all 201 tests in those classes passed. Frontend: 845 of 846, the one failure being the identity-document-types test.

**Carried forward:** the one identity-document-types frontend failure; Pashto and narrow screens not checked in a browser; native review of Dari and Pashto; the development database needs a backup and your word before these migrations, the permission sync and demo seeding. Committed together with table 191 afterwards, on the owner's word.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A: rows are never deleted, cancel withdraws) | [x] 20 Localization
[x] 21 Exports (N/A: none asked) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

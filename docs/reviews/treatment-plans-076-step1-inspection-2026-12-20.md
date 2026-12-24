# 076 treatment_plans | Step 1 inspection | 20 December 2026

Sheet: R1.6, S05 Treatment plans, sessions & procedures, size M (2 days, working days 116-117), **protected** lifecycle (no routine soft delete of signed, posted or evidentiary rows; correction through approved actions; draft deletion only if explicitly approved). Needs: clinics, dentists, patient_consents, patients. Used later by: treatment_plan_items (077), treatment_sessions. Next table after this one: 77.

**Status of earlier tables:** 064 to 075 are closed (075 closed on 17 December; a demo access seeder was added to it on 20 December). 060 and 062 stay open on a PostgreSQL blocker. Table 074 `dental_finding_surfaces` was never opened and 076 does not need it. About 96 old-path test failures from another session's migration-folder reorganisation are untouched. Dentist sign-off and clinician review of codes remain carried forward as unconfirmed.

## Findings

**New app.** No migration, model, route, service, page, factory, seeder, permission or translation for `treatment_plans` (searched app, database, routes, resources, config, tests and lang). Nothing to extend; everything is new.

**Legacy app (`D:\dental\dentalMIS`) and the v5 documentation.** The legacy app has no `treatment_plans` migration or table. It only has the old permission `clinical.treatment_plans.manage` (RBAC seeder and a label), which says nothing about the table. The v5 documentation lists the table with the same 11 fields as your sheet, with three differences:

| Field | v5 documentation | Your sheet |
|---|---|---|
| `plan_no` | VARCHAR(48) | VARCHAR(40) |
| `status` | VARCHAR(24) | VARCHAR(40) |
| `consent_id` | **NULL allowed** | **required** |

I follow the sheet (it is the newer instruction). The `consent_id` difference matters for decision 3 below. The documentation suggests only "scoped clinical workflow; create, read and correct with explicit grants, audit and retention safeguards; no unrestricted CRUD", which matches this plan.

**Dependencies:**
- `clinics`, `patients` (`UNIQUE (clinic_id, id)`, clinical access rules, deceased and merged patients closed), `dentists` (`UNIQUE (clinic_id, id)`, active status, dated branch assignments, user link through `employees.user_id`): all closed earlier. I did not re-open their sign-off records.
- `patient_consents` (061, closed 16 December): states draft, given, withdrawn, voided; `given_at`; linked to a template version (`consent_template_versions`). It has `UNIQUE (clinic_id, id)` only. A composite key that also proves the consent belongs to the same patient needs `UNIQUE (clinic_id, patient_id, id)` on it, which is an additive index on a closed table (decision 2). Its parent chain includes table 060, which is still open on PostgreSQL, so 061's own sign-off carries that caveat.
- Consent template types in the seeded drafts: GENERAL, SURGICAL, ENDODONTIC, IMPLANT, ORTHODONTIC (treatment) and ANESTHESIA, RADIOGRAPHY, PHOTOGRAPHY (not a treatment decision).
- `document_numbering_policies` (067, 068) handle finance documents only (invoice, receipt, credit note, refund, payment, quotation); a treatment plan number is not one of them, and adding a type means changing those closed tables (decision 5).

**Gaps the sheet leaves open (these need your decisions):**
1. No `branch_id`, but access in this app is by branch membership. A plan needs the branch where it was made (decision 1).
2. "Accepted plans change by new version" has no column for it (decision 4).
3. `consent_id` is required, yet a plan starts as a draft before any treatment consent is given (decision 3).
4. The sheet gives no creator column, and no history of who moved the plan when (decision 6).
5. Who may act in each state, and whether a draft can be deleted, are not stated.
6. `plan_no` has no rule for how it is made (decision 5).
7. `notes` is sensitive: restricted and never logged.

## Proposal

### Columns (the 11 sheet columns plus additive ones; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, FK clinics.id; fixed |
| `branch_id` (**added**) | BIGINT | required, composite FK to clinic_branches; fixed; where the plan was made |
| `patient_id` | BIGINT | required, composite FK (clinic_id, patient_id) to patients; fixed |
| `primary_dentist_id` | BIGINT | required, composite FK (clinic_id, dentist_id) to dentists; changes only while draft |
| `plan_no` | VARCHAR(40) | required; unique within the clinic; made by the system, never edited |
| `plan_date` | DATE | required; valid calendar date, not in the future; changes only while draft |
| `status` | VARCHAR(40) | required; draft, proposed, accepted, in_progress, completed, rejected, cancelled (+ superseded, decision 4); CHECK and PHP enum |
| `notes` | TEXT | optional, up to 2000 characters, **sensitive**; changes only while draft |
| `consent_id` | BIGINT | composite FK (clinic_id, patient_id, consent_id) to patient_consents; required (see decision 3) |
| `supersedes_plan_id` (**added**) | BIGINT | optional, composite self-key; same clinic and patient; set only when the row is created as a new version |
| `created_by` (**added**) | BIGINT | required, FK users.id; fixed |
| `created_at`, `updated_at` | TIMESTAMPTZ | required; UTC text in SQLite, as in 075 |

Keys and indexes: primary key `id`; `UNIQUE (clinic_id, plan_no)`; `UNIQUE (clinic_id, id)` and `UNIQUE (clinic_id, patient_id, id)` and `UNIQUE (clinic_id, branch_id, id)` so that plan items, sessions and procedures can tie to the plan later; composite tenant foreign keys on branch, patient, primary dentist, consent and the superseded plan; indexes on clinic, patient, primary dentist, consent, (clinic, branch, plan date) and creator; one plan supersedes at most one earlier plan (unique `supersedes_plan_id`). No `deleted_at`.

### States and moves (all moves are named actions; nothing is edited freely)

- draft (start) → proposed | cancelled
- proposed → accepted | rejected | cancelled
- accepted → in_progress | cancelled | superseded
- in_progress → completed | cancelled | superseded
- completed, rejected, cancelled, superseded: final.
- New rows are inserted only as draft. A plan is never deleted.
- Content (patient, branch, creator, plan number, creation time) never changes. Notes, plan date, primary dentist and consent change only while draft; once proposed they are frozen. An accepted plan is changed by creating a **new version** (a new draft that supersedes it); when the new version is accepted the old one becomes superseded in the same transaction.
- Database triggers enforce the moves and the frozen content; the service enforces consent, dentist and patient rules.

### Service and access rules

- Permissions (default deny, branch-scoped, High): `clinic.treatment_plans.view`, `.create` (draft), `.update` (draft edit), `.propose`, `.accept`, `.reject`, `.progress` (start and complete), `.cancel`, `.revise` (new version). Each action also needs patient view at the branch.
- Who acts: the primary dentist (the user linked to that dentist) creates, edits, proposes, starts, completes and revises the plan; accepting or rejecting records the patient's decision and needs only the `accept` or `reject` permission (a front-desk user may record it); cancelling needs the `cancel` permission and the primary dentist or the permission holder named in decision 7.
- Consent: `consent_id` must belong to the same patient and clinic, be in state **given**, and use a treatment-type template (GENERAL, SURGICAL, ENDODONTIC, IMPLANT, ORTHODONTIC). Proposing, accepting and starting need the consent still **given** (a withdrawn consent stops these moves); completing and cancelling do not.
- Patient visible at the branch and not closed (deceased, merged); primary dentist active and assigned to the branch; plan date not in the future.
- One transaction per action with the patient row locked, signed audit events `treatment_plan.created|updated|proposed|accepted|rejected|started|completed|cancelled|superseded`; the audit records ids, status and field names only, never the notes.
- Append-only `treatment_plan_events` history (clinic, plan, from status, to status, actor, time), as in 075.
- Screen: branch page `clinics/{clinic}/branches/{branch}/treatment-plans` with list (patient number, plan number, dentist, plan date, status), filters, sort, paging, detail with history and one named button per action, English, Dari and Pashto, right-to-left test; sidebar entry under Clinical.
- Demo-only seeder (local and testing) with synthetic text; migration under `database/migrations/findings/` or a new `treatment` folder (your pick).
- PostgreSQL is not built (the waiver is asked at close, as before).

## Questions for you

1. **Branch.** Add a required `branch_id` (where the plan was made) so access follows branch membership like 072 to 075? *Recommended: yes.*
2. **Consent key.** Add the additive `UNIQUE (clinic_id, patient_id, id)` on the closed `patient_consents` table so the database itself proves the consent belongs to the same patient? It changes no data and no rule of 061. *Recommended: yes.*
3. **Consent timing.** The sheet makes `consent_id` required in every state, so a plan could not even be drafted before the patient signs. Keep it required always, or allow it empty while draft and required from "proposed" on? *Recommended: empty only while draft; required (and given) from proposed on. If you keep the sheet strictly, no draft can exist before consent.*
4. **New versions.** Add `supersedes_plan_id` and a final state **superseded** (the only addition to the seven states) so an accepted plan changes by a linked new version, each with its own plan number? *Recommended: yes. Without it there is no way to represent "accepted plans change by new version".*
5. **Plan number.** The system makes `plan_no` like `TP-000001` per clinic inside the transaction (clinic row locked) and nobody types or edits it, instead of adding a document type to the closed numbering tables? *Recommended: yes.*
6. **Creator and history.** Add `created_by` and the append-only `treatment_plan_events` history? *Recommended: yes.*
7. **Who acts and deletion.** Primary dentist for dentist actions, `accept`/`reject` permission holders for the patient's decision, and cancelling by the primary dentist or anyone with `cancel`; and **no deletion at all**, not even a draft (a wrong draft is cancelled and stays in the record)? *Recommended: yes to all.*

If you answer "Approve as recommended", Step 2 is recorded and Step 3 (migration, enum, models, factory, demo seeder, schema tests) starts only on your next go-ahead.

## Step 2 approval recorded on 20 December 2026

The owner replied **"Approve as recommended"**. All seven recommendations are approved: (1) required `branch_id`; (2) additive `UNIQUE (clinic_id, patient_id, id)` on `patient_consents`; (3) `consent_id` empty only while draft, required and given from proposed on; (4) `supersedes_plan_id` and the final state `superseded` (eight states in all); (5) system-made `plan_no` like TP-000001 per clinic; (6) `created_by` and the append-only `treatment_plan_events`; (7) primary dentist for dentist actions, accept and reject permission holders for the patient's decision, cancel by the primary dentist or a `cancel` holder, and no deletion at all. Step 3 has not started and waits for the owner's "Start Step 3".

## Step 3 evidence | 20 December 2026

Built (additive; shared files touched are listed at the end):
- [Migration](../../database/migrations/treatment/2026_12_20_100000_create_treatment_plans_table.php) in a new `treatment` folder, refusing PostgreSQL; `down()` refuses when either table has rows, drops the events first and removes the consent index. It creates three things:
  - **Unique index `patient_consents_clinic_patient_id`** on `(clinic_id, patient_id, id)` of the closed `patient_consents` table (approved decision 2). It changes no data and no rule of 061.
  - **`treatment_plans`**: the 11 sheet columns plus `branch_id`, `supersedes_plan_id`, `created_by`; `plan_no` 1 to 40 characters of capital letters, digits and hyphens; `plan_date` a real calendar date; status one of the eight states; notes 1 to 2000 characters, non-blank, no NUL; both times in the UTC format. No `deleted_at`. Composite tenant keys to branch, patient, primary dentist, consent (clinic, patient and consent together) and the plan it replaces (same clinic and patient); unique plan number per clinic; unique (clinic, id), (clinic, patient, id), (clinic, branch, id) for later plan items and sessions; at most one new version per plan; a plan cannot replace itself; consent required in every state except draft and cancelled. Indexes on clinic, patient, primary dentist, consent, (clinic, branch, plan date) and creator.
  - **Triggers:** a plan starts only as a draft; a new version can only be made of an accepted or running plan; identity (clinic, branch, patient, plan number, replaced plan, creator, creation time) never changes; dentist, date, notes and consent change only while the plan is a draft; status moves only draft to proposed or cancelled, proposed to accepted, rejected or cancelled, accepted to in_progress, cancelled or superseded, in_progress to completed, cancelled or superseded; a plan becomes superseded only once a new version of it is accepted (or later); completed, rejected, cancelled and superseded rows never change again; no delete.
  - **`treatment_plan_events`** (approved history table): clinic, plan, from status, to status, actor, time. The first event has no from status and goes to draft; every later event must start where the previous one ended and follow an allowed move; tied to the same clinic's plan; no update, no delete. It holds no clinical text.
  - Rules that read other tables (patient not closed, consent given and of a treatment type, dentist active and assigned, the acting dentist, the plan-number sequence, the clock) are left to the Step 4 service, as in 072 to 075.
- [TreatmentPlanStatus](../../app/Enums/TreatmentPlanStatus.php) enum with the allowed moves; [TreatmentPlan](../../app/Models/TreatmentPlans/TreatmentPlan.php) and [TreatmentPlanEvent](../../app/Models/TreatmentPlans/TreatmentPlanEvent.php) models (notes hidden from serialization; no soft delete); [factory](../../database/factories/TreatmentPlans/TreatmentPlanFactory.php) with synthetic notes, a first event on creation and a `moved` state that records each event.
- [DemoTreatmentPlanSeeder](../../database/seeders/TreatmentPlans/DemoTreatmentPlanSeeder.php): demo-only; five plans per demo clinic with plan numbers TP-DEMO-1 to 5: a draft, a draft cancelled, a plan proposed then rejected, a plan accepted and then replaced by a new version (superseded), and that new version accepted and running. "Demo plan ..." notes only; idempotent; each step writes its history event and a signed console audit without any notes; rolls back if audit fails; listed in `DemoDataSeeder` after the diagnoses seeder. A plan past draft needs a given treatment-type consent of the patient; the demo consent seeder (`DemoPatientConsentSeeder`) is not part of `DemoDataSeeder`, so without it only the two drafts per clinic are made and the rest are skipped.

Evidence:
- [TreatmentPlanSchemaTest](../../tests/Feature/TreatmentPlanSchemaTest.php): 8 tests, 296 assertions pass. They cover: replay with exact column lists, indexes and the consent index, factory and populated-rollback refusal; about 35 invalid inserts rejected (bad plan numbers, duplicate plan number in the same clinic while the same number in another clinic is accepted, bad dates, blank, long or NUL notes, any starting status other than draft, a missing consent past draft, another patient's, another clinic's or an unknown consent, another clinic's dentist, patient or branch, bad times, replacing an unknown plan); every status pair walked for all eight states (allowed ones accepted, all others refused); draft edits allowed and frozen after leaving draft; identity columns refused; finished plans frozen; deletes refused; the new-version flow (draft and proposed plans cannot be replaced, another patient's plan cannot, one version per plan, no self-replacement, the old plan superseded only once the new version is accepted, a running plan can be replaced too); history events ordered, chained, tied to their clinic and append-only; factory states keep the same history; seeder idempotent (10 plans over two clinics, drafts only without consents, consents of treatment types only, audit counts, all console, no notes in any audit table), skips missing data, rolls back on audit failure and is in the demo list.
- One earlier test changed (a few lines): `PatientConsentSchemaTest::test_replay_...` now rolls the 076 migration back and forward around its replay of the 061 migration, because a plan table that references `patient_consents` makes the table impossible to drop and rebuild alone. With the other consent tests: 62 tests, 1391 assertions pass.
- PHPStan and Pint pass on my files (the seeder keeps its plan list behind a typed method so PHPStan can read it). Pint only touched my own files this time.
- Run on a **copy** of the development database: the new migration applied to the copy only (clean) and the full demo seeder run; 4 plans (2 drafts, 2 cancelled drafts, because the dev copy has no given consents) with 6 history events; the consent index present; the foreign-key check found no violation; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 076, permission sync and seeders are still pending there).
- Not yet built: permissions, policy, validation, service, plan-number sequence, routes, screen (Steps 4 and 5). Table 74 was not opened.
- Shared files touched: `database/seeders/DemoDataSeeder.php` (one import and one list line) and `tests/Feature/PatientConsentSchemaTest.php`; the 061 table itself gains only the unique index.

## Step 3 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 3"**: checkpoints 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above. Step 4 (permissions, policy, validation, service, plan-number sequence, audit, HTTP, listing) has not started and waits for the owner's "Start Step 4".

## Step 4 evidence | 20 December 2026

Built (validation, permissions, policy, service, plan numbers, audit, HTTP and listing; the screen is Step 5):
- **Permissions** (High, default deny, branch-scoped): `clinic.treatment_plans.view`, `.create`, `.update`, `.propose`, `.accept`, `.reject`, `.progress` (start and complete), `.cancel`, `.revise`, added to [Permission.php](../../app/Models/Permissions/Permission.php) and [config/permissions.php](../../config/permissions.php). No role is granted them; no permission sync was run.
- [TreatmentPlanPolicy](../../app/Policies/TreatmentPlanPolicy.php): every action needs patient view, plan view and its own permission at the branch. The dentist actions (create, edit, propose, start, complete, new version) also need the user to be the plan's primary dentist (linked through the employee record to that active dentist). Accepting and rejecting record the patient's decision and cancelling closes a plan out, so they need only their permission.
- [Request](../../app/Http/Requests/TreatmentPlans/TreatmentPlanRequest.php): create takes patient, primary dentist, plan date (`Y-m-d`), optional notes (2000 characters) and optional consent; edit takes any of dentist, date, notes, consent; propose takes an optional consent; the other actions take nothing; any other field or query string is refused (so a typed plan number, status, creator or replaced plan is refused).
- [Service](../../app/Services/TreatmentPlans/TreatmentPlanService.php): one transaction per action with the patient row locked.
  - Plan number: `TP-000001`, next per clinic, made inside the transaction with the clinic row locked; nobody types it.
  - Rules: closed patient (deceased or merged) gets no new plan, edit or move, but an open plan can still be cancelled; dentist active and assigned to the branch; plan date not in the future (branch local date); consent must be **given**, the patient's own and of a treatment type (`config/treatment-plans.php`: GENERAL, SURGICAL, ENDODONTIC, IMPLANT, ORTHODONTIC).
  - Moves: propose, accept and start need the consent still given; complete and cancel do not. Edit only while draft; no change when empty.
  - **New version:** an accepted or running plan without a version already gets a new draft that copies dentist, notes and consent (the consent only if still given) with today's date and the next plan number, linked to the old plan. Accepting the new version moves the old plan to superseded in the same transaction, with its own history event and audit.
  - Every status change writes its history event; a plain draft edit does not. SQL errors are replaced by a generic error so notes never leak. Nothing is deleted.
- **Audit:** signed events `treatment_plan.created|updated|proposed|accepted|rejected|started|completed|cancelled|superseded` with ids, status and field names only; the notes never appear (not even a "changed" value beyond the field name). Audit failure rolls back the write and its history event, including both plans of a superseding accept.
- [Routes](../../routes/treatment-plans.php) and [controller](../../app/Http/Controllers/Clinic/TreatmentPlans/TreatmentPlanController.php): list, options, detail, create, edit (PUT), propose, accept, reject, start, complete, cancel (PATCH) and new version (POST `/revise`) under `clinics/{clinic}/branches/{branch}/treatment-plans`; no delete route. The list searches plan or patient number, filters by patient, primary dentist, status and plan-date range, sorts by plan date, status, plan number or dentist, and pages by 10, 25, 50 or 100; it never contains the notes. The options give patients by number, a patient's usable consents and the user's own dentist records (create permission only). The detail (`no-store`) gives notes, consent, history, the plan it replaces or the version that replaced it, and exactly what the user may do. `bootstrap/app.php` registers the route file and adds the access-denied page for `clinic.treatment_plans.*`.

Evidence:
- [TreatmentPlanAccessTest](../../tests/Feature/TreatmentPlanAccessTest.php): 8 tests, 276 assertions pass. They cover: the full lifecycle (create, edit, propose, accept by a front-desk user, start, complete, reject, cancel), each audited with the right history and plan numbers, and neither the notes (Latin or Dari) nor any edited text in any audit or history table; bad input (future or malformed date, long notes, unknown or another clinic's dentist, a dentist whose assignment ended, withdrawn, draft, other-patient, other-clinic or non-treatment consents, unexpected fields and query strings, another clinic's patient); a withdrawn consent blocking accept but not completion or cancellation; the new-version flow including supersede, history, audit, one version per plan and a copy that drops a withdrawn consent; listing, search, filters, sort and paging without notes, and the options; another clinic or branch unable to read, change or link (404, 403, 422, rows unchanged) and each permission opening only its own action; only the primary dentist making dentist actions while a manager can record the decision and cancel; closed patients and audit failures (including a superseding accept) rolling back.
- Full PHP suite: 1461 tests, 1365 passed, 27197 assertions, **96 errors, all the known old-path failures**, none in 076. PHPStan and Pint pass on my files.
- Not done: the React screen, sidebar link and Dari/Pashto text (Step 5). No role was granted the new permissions and the development database was not touched. Table 74 was not opened.
- Shared files touched: `Permission.php`, `config/permissions.php`, `bootstrap/app.php`; new `config/treatment-plans.php`.

## Step 4 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 4"**: checkpoints 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing and 12 Search are accepted on the evidence above, including the rule that an open plan of a closed patient can still be cancelled (the owner did not ask to change it). Sorting, filtering and paging are built and tested in the listing but stay unticked until Step 6. Step 5 (React screen) has not started and waits for the owner's "Start Step 5".

## Step 5 evidence | 20 December 2026

Built the screen:
- [Page](../../resources/js/pages/clinic/treatment-plans/index.tsx) `clinic/treatment-plans/index` (the controller `index` renders it for browsers and still returns JSON for JSON requests). Branch list with search by plan or patient number, filters (dentist, status, from, to), sort, order, rows per page and paging. Each row shows plan number, patient number, dentist, plan date and a status badge.
- Detail panel: dentist, date, consent (type, given time, and a warning when no longer given), notes, the plan it replaces or that replaced it, and history. **One named button per action**, shown only when the server says the user may: Edit plan, Propose, Accept, Reject, Start, Complete, New version, Cancel plan (asks to confirm). New treatment plan button only with create permission; the form searches patients by number, offers only the user's own dentist records and the patient's given treatment consents.
- States: loading, empty list, validation messages (422), error, and an access-denied page for 401/403/404/419. Layout is right to left with `dir="auto"` notes and `<bdi>` for numbers and dates; dates and times are labelled UTC.
- Sidebar: **Treatment plans** under Clinical through `treatmentPlansUrl` in `HandleInertiaRequests`, `global.d.ts` and `app-sidebar.tsx`; shown only to users holding the view permissions at the branch.
- Text: 27 Dari and 27 Pashto strings added (machine-drafted, **need native review**).

Evidence:
- `tests/frontend/treatment-plans.test.tsx`: 7 tests (list right to left without notes, create button and empty state, search/reset/paging, open plan and propose with history, hidden actions and a new version, creating a plan from server choices, validation and access denied) plus a sidebar test. Frontend suite: 77 files, 339 tests pass.
- PHP: new screen test (Inertia component, props, no notes in page HTML, reader without create, no plan permission and another clinic get the forbidden page). `TreatmentPlan|Sidebar|Inertia` filter: 27 tests, 1023 assertions pass. Full PHP suite: 1462 tests, 1366 passed, **96 errors, all the known old-path failures**.
- `tsc --noEmit`, `npm run build`, PHPStan and Pint pass on my files. ESLint is not runnable here.
- **Not verified in a real browser**; only component tests and server tests ran. The development database was not touched.

## Step 5 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 5"**: checkpoints 16 React UI and 20 Localization are accepted on the evidence above (Dari and Pashto text still needs native review; the screen is not verified in a real browser). Step 6 has not started and waits for "Start Step 6".

## Step 6 evidence | 20 December 2026

Final runs (no code changed since Step 5):
- Full PHP suite: 1462 tests, 1366 passed, **96 errors, all the known old-path failures**, none in 076. 076 filter: 17 tests, 626 assertions pass (8 schema, 8 access, 1 screen).
- Frontend: 77 files, 339 tests pass. `tsc --noEmit` and `npm run build` pass. PHPStan and Pint pass on every 076 file.

Sheet tests mapped to ours:
| Sheet test | Covered by |
|---|---|
| Valid create and update, audited | Access: full lifecycle (create, edit, every move; audit and history checked, no notes anywhere) |
| Linking another clinic's record rejected | Schema: invalid values and foreign links (composite patient, dentist, consent, branch, replaced plan); Access: other clinic's patient, dentist and consent refused |
| Duplicate plan number rejected | Schema: unique plan number per clinic; Access: numbers made by the system, typed `plan_no` refused |
| Invalid state change rejected | Schema: moves only along the allowed path, content frozen; Access: invalid moves return 422, final plans never change |
| Another clinic cannot read or change | Access: other clinic and branch get 404/403 on list, detail and every action; rows unchanged |

Checkpoints this step asks to tick:
- 13 Sorting, 14 Filtering, 15 Pagination: listing test (sort by date, number, dentist, status; filters patient, dentist, status, date range, search; per page 10/25/50/100, invalid values refused) and the screen controls (vitest).
- 17 Create and 18 Update: create, edit while draft, each named status action, new version; all audited, with permission, primary-dentist and closed-patient rules.
- 22 Automated tests and 23 Acceptance tests: the runs and mapping above.
- **19 Delete / restore: N/A, needs "Confirm N/A".** Reason: a treatment plan is never deleted, not even a draft. Database triggers refuse deletion of plans and history, there is no delete route or button, and a plan that is no longer wanted is cancelled (or superseded by a new version), which keeps the record. So there is nothing to restore.
- **21 Exports: N/A, needs "Confirm N/A".** Reason: the sheet asks for no export and plan notes are restricted clinical text; a plan list or file export would copy them out of the audited screen. No export was built.

Not done: Step 7 (close, with the PostgreSQL waiver). Dari/Pashto text needs native review; the screen is not verified in a real browser; the development database is untouched.

## Step 6 acceptance recorded on 20 December 2026

The owner replied **"Confirm N/A and accept"**: 19 Delete / restore and 21 Exports are N/A for the reasons written above; 13, 14, 15, 17, 18, 22 and 23 are accepted. Only 24 Close remains; it waits for "Approve and close" with the PostgreSQL waiver.

## Close recorded on 20 December 2026

The owner replied **"Approve and close"**. Table 076 `treatment_plans` is closed with all 24 checkpoints done (19 Delete / restore and 21 Exports N/A). **PostgreSQL waiver:** the owner accepts closing without a PostgreSQL build or run of this table; the SQLite migration refuses other databases, as for the earlier closed tables.

Open items carried forward: the 96 old-path test errors in older tests; the development database still needs a backup and the owner's word before migrations 062 to 076, permission sync, role sync and demo seeding; Dari and Pashto text needs native review; the screen is not verified in a real browser; a dentist sign-off of plan states and consent types is unconfirmed; tables 060 and 062 stay open on PostgreSQL. Table 074 was never opened. Table 077 `treatment_plan_items` is next and opens only on "Open 77".

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Status: Closed on 20 December 2026. 01 to 24 done (19 and 21 N/A).

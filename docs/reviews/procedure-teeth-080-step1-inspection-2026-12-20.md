# 080 procedure_teeth | Step 1 inspection | 20 December 2026

Sheet: R1.6, S05 Treatment plans, sessions & procedures, size S (1 day, working day 130), **protected** lifecycle (no routine soft delete of signed, posted or evidentiary rows; correction, reversal, void or archival through approved actions; draft deletion only if explicitly approved). Needs: session_procedures, teeth. Used later by: no other table. Next table after this one: 81 financial_accounts.

Status: Closed on 20 December 2026. 01 to 24 done (13 to 15, 19, 21 N/A).

## Findings

**New app.** No migration, model, route, service, page, factory, seeder, permission or translation for `procedure_teeth` (searched app, database, routes, resources, config, tests, lang and docs). The only hit is the 079 note, which says this table comes next and that 079 left `UNIQUE (clinic_id, id)` and `(clinic_id, session_id, id)` on `session_procedures` for it.

**Legacy app (`D:\dental\dentalMIS`).** No procedure-tooth, treatment-tooth or visit-tooth table, model, migration or page (searched database, app and docs; the only tooth hits are the new-style tooth numbering contract docs). Nothing to carry over.

**Dependencies (are they signed off?):**

| Needed table | State | Useful for this table |
|---|---|---|
| `session_procedures` (079) | **closed today** (PostgreSQL waiver) | `UNIQUE (clinic_id, id)` and `(clinic_id, session_id, id)`; states planned, performed, signed, entered_in_error; the session holds branch and patient; optional `plan_item_id` |
| `teeth` | built read-only (52 rows: 32 permanent and 20 primary FDI codes), identity immutable and deletes refused; the older notes say its **final owner sign-off was still awaiting** the read-only scope confirmation | `id`, `tooth_code`, `dentition_type`, `tooth_name`; the clinic's own numbering (FDI, Universal, Palmer) comes from the existing `ToothNumbering` and `ToothMappingQuery` services |

Related, already closed: `diagnoses.tooth_id` is nullable, and a plan item reaches its diagnosis, so an item has zero or one tooth (not a set).

## Proposed design

The sheet gives three columns: `procedure_id` and `tooth_id` as a composite primary key, plus `clinic_id` (review addition). It is a pure link table: which teeth a performed or planned procedure covers (a filling on one tooth, a bridge over three, an extraction of two). It carries no surfaces (no `tooth_surfaces` table exists yet; that is the later surface work) and no status.

### Columns ([proposed] marks the sheet's two to confirm)

| Column | Type | Rule |
|---|---|---|
| `procedure_id` | BIGINT, required, **PK part** [proposed] | part of the composite key; with `clinic_id` a composite FK to `session_procedures (clinic_id, id)`, restrict |
| `tooth_id` | BIGINT, required, **PK part** [proposed] | FK to `teeth.id`, restrict |
| `clinic_id` | BIGINT, required [review addition] | FK to `clinics.id`; tenant key for the composite FK, so a procedure of one clinic can never take a link of another |
| `created_by`, `created_at` (my additive) | user id, UTC text time | who linked the tooth and when |

Primary key `(procedure_id, tooth_id)` (one tooth once per procedure). Indexes: `(tooth_id)` for "every procedure on this tooth" (the later tooth history, patient_tooth_events), `(clinic_id, procedure_id)`. Created on in-memory SQLite like 064 to 079 (SQLite only; PostgreSQL waiver at close).

**Gaps the sheet leaves open (these need your decisions):**
1. **No status and no delete rule.** "Protected" says no routine deletion of evidence. A procedure's teeth are part of its clinical record once it has been performed. While the procedure is only **planned** it is a draft, so setting its teeth is draft editing; this needs your explicit approval (decision 2).
2. **Is a tooth required?** Some services are not tooth-specific (scaling, an examination, a consultation). `clinic_services` has no "needs a tooth" flag. I would allow a procedure with no teeth (decision 3).
3. **Plan item link.** A plan item has at most one tooth through its diagnosis. A procedure linked to an item may cover that tooth and others, or none (decision 3).
4. **Which dentition.** A patient may have mixed dentition, so any of the 52 teeth is allowed for any patient; I do not guess age (decision 4).
5. **Permissions.** The sheet names view, create and update. Teeth are part of the procedure, so a person who can add a procedure should not need a second permission by default; but the sheet asks for its own (decision 5).

### Decisions I need from you

1. **Shape.** The sheet's three columns plus `created_by` and `created_at`; no status, no surfaces, no history table (the audit log records each add and removal). *Recommended: yes.*
2. **Lifecycle (protected).** Teeth can be added and removed (draft deletion, explicitly approved here) **only while the procedure is planned and its session is planned or in progress**. Once the procedure is performed, signed or voided, or the session is signed or cancelled, the links are frozen and never deleted; the database enforces this by trigger, with a no-delete trigger after perform. A voided planned procedure keeps its links. *Recommended: yes. Alternative: links can never be removed, only added (a wrong tooth would then mean voiding the whole procedure).*
3. **Teeth required?** No: zero teeth is allowed; a linked plan item's tooth is preselected on the screen but not forced. The same tooth cannot repeat. *Recommended: yes. Alternative: require at least one tooth before **perform** (not before create), which would block scaling and consultations unless the service is marked.*
4. **Dentition.** Any permanent or primary tooth for any patient, unrestricted by age. *Recommended: yes.*
5. **Permissions** (High, default deny, branch-scoped): `clinic.procedure_teeth.view`, `.create` (add a tooth), `.update` (remove a tooth, while planned), each also needing patient view, session view and procedure view at the branch. Setting teeth through the procedure form needs the matching procedure create or update permission as well. Only people who may edit the procedure may set its teeth; the session's dentist is not required. Dentist role gets view only; no role sync. Closed patients (deceased, merged): refused everything. *Recommended: yes.*
6. **Service and rules.** One transaction per change with the procedure and session rows locked; replace-all is one call (the screen sends the whole chosen set) with audit events `procedure_tooth.added` and `procedure_tooth.removed` (ids only: procedure and tooth ids, never notes, fees or reasons); an audit failure rolls the change back; a signed or cancelled session freezes the teeth through the procedure rule. *Recommended: yes.*
7. **Screen.** No new page: a **Teeth** chooser inside the Add and Edit procedure form of the session panel and a read-only Teeth line in the procedure detail, labelled with the clinic's own numbering system (existing service), with English, Dari and Pashto text, right-to-left, and validation, empty, loading and access-denied states. Teeth are listed only with their procedure; there is no separate list, search, sort, filter, page or export (N/A with reasons at close). *Recommended: yes.*
8. **Later links.** Surfaces per tooth (a later table), tooth history events and invoice mapping are left to their own tables; this table only adds `INDEX (tooth_id)`. *Recommended: yes.*
9. **Seed and close.** Demo-only seeder (local and testing only) adding teeth to the existing demo procedures (the filling on one tooth, a bridge-like pair); migration folder `database/migrations/treatment/`; PostgreSQL waiver at close, as for 064 to 079. *Recommended: yes.*

**Sheet test (Step 6), to be written:** valid create succeeds and is audited. I add: another clinic's procedure or an unknown tooth is rejected; a duplicate tooth is rejected; teeth freeze after perform and with a signed or cancelled session; closed patients refused; each permission opens only its action; audit rollback; the form sends and shows the chosen teeth.

## Step 2 approval recorded on 20 December 2026

The owner replied **"Approve as recommended"**. All nine recommendations are approved as written: (1) the sheet's three columns plus created_by and created_at, no status, no history table; (2) draft deletion of a tooth link only while the procedure is planned (session planned or in progress), frozen and undeletable afterwards; (3) zero teeth allowed, a plan item's tooth preselected but not forced, no repeated tooth; (4) any of the 52 teeth for any patient; (5) permissions clinic.procedure_teeth.view, .create, .update (High, branch-scoped, default deny), dentist role view only, closed patients refused; (6) transactional replace-all with audit procedure_tooth.added and .removed (ids only), audit failure rolls back; (7) Teeth chooser inside the procedure form, no new page, no list, search, sort, filter, page or export; (8) surfaces, tooth history and invoice links left to their own tables; (9) demo-only seeder, treatment migration folder, PostgreSQL waiver at close. Step 3 has not started and waits for "Start Step 3".

## Step 3 evidence | 20 December 2026

Built (checkpoints 03 Migration, 04 Model, 05 DB integrity):
- [Migration](../../database/migrations/treatment/2026_12_20_140000_create_procedure_teeth_table.php) `procedure_teeth`: `procedure_id`, `tooth_id`, `clinic_id`, `created_by`, `created_at` (UTC text, checked); primary key `(procedure_id, tooth_id)`; composite tenant key `(clinic_id, procedure_id)` to `session_procedures(clinic_id, id)`; `tooth_id` to `teeth.id`; clinic and user keys; all restrict; indexes on tooth, clinic and procedure, and creator; no id, no soft delete, no status. SQLite only (refuses other databases; PostgreSQL waiver at close).
- Triggers (the protected lifecycle of decision 2): a link can be **added or removed only while its procedure is planned and its session is planned or in progress**; once performed, signed or voided the links are frozen and cannot be deleted; a link is **never edited**. `down()` refuses while rows exist.
- [ProcedureTooth model](../../app/Models/TreatmentPlans/ProcedureTooth.php) (composite key, no timestamps, guarded, refuses update and delete; relations to procedure, tooth and creator), `SessionProcedure::teeth()`, [factory](../../database/factories/TreatmentPlans/ProcedureToothFactory.php).
- Demo seeder: the 079 [DemoSessionProcedureSeeder](../../database/seeders/TreatmentPlans/DemoSessionProcedureSeeder.php) now links teeth while each demo procedure is still planned (24 and 25 for the planned one, 16 for the performed one, 26 for the signed one), with a console audit `procedure_tooth.added` per link (ids only); idempotent through the procedure's note. This is the small additive change to the closed 079 seeder that decision 9 needs, because the links freeze after perform.
- One adjusted older test: `ClinicRoomAccessTest` drops `procedure_teeth` first when it stands in a plain table for the session procedures.

Evidence:
- [ProcedureToothSchemaTest](../../tests/Feature/ProcedureToothSchemaTest.php): 6 tests pass: valid links, one tooth once per procedure, model, factory and relations, key columns and indexes; eleven invalid values and foreign links (unknown tooth or procedure, another clinic's id, missing values, bad times); links editable only by remove and add while planned, frozen and undeletable after perform and after void, nothing addable then; a planned session still takes teeth; parents cannot be deleted or retargeted; model refuses updates and deletes; `down()` refuses with rows.
- [SessionProcedureDemoSeederTest](../../tests/Feature/SessionProcedureDemoSeederTest.php) (4 tests) now also checks 8 links, the four tooth codes, 8 audits and rollback of the links with the batch.
- **Full PHP suite:** 1528 tests, 1428 passed, 29112 assertions; the 96 old-path errors as before and the 4 `AdministratorBaselineTest` failures from another process's edit; nothing involves 080. PHPStan 0 errors and Pint clean on my own files only.
- **Dev-database copy** (the real database was not touched): all migrations through 080 ran, permissions sync and the full demo seed ran clean, 8 links, foreign key check empty; the copy was deleted.

Not verified: PostgreSQL (waiver at close). Step 4 (permissions, policy, validation, service, audit, HTTP) has not started.

## Step 3 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 3"**: checkpoints 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above, including the small additive change to the closed 079 demo seeder. Step 4 has not started and waits for "Start Step 4".

## Step 4 evidence | 20 December 2026

Built (validation, permissions, policy, service, audit, HTTP; the screen is Step 5):
- **Permissions** (High, default deny, branch-scoped): `clinic.procedure_teeth.view`, `.create` (add a tooth), `.update` (remove a tooth), in [Permission.php](../../app/Models/Permissions/Permission.php) and [config/permissions.php](../../config/permissions.php). The dentist role's matrix entry gets **view only**; no role sync was run. `bootstrap/app.php` adds the access-denied page for `clinic.procedure_teeth.*`.
- [SessionProcedurePolicy](../../app/Policies/SessionProcedurePolicy.php): `authorizeTeeth` needs tooth view always, tooth create when a tooth is added and tooth update when one is removed, on top of the procedure's own create or update permission and the patient, session and procedure view permissions.
- [Request](../../app/Http/Requests/TreatmentPlans/SessionProcedureRequest.php): `tooth_ids` is an optional list on procedure create and update (at most 52, whole numbers, **no repeats**), and is the only (always present, may be empty) field of the teeth call; unexpected fields and query strings are refused.
- [ProcedureToothService](../../app/Services/TreatmentPlans/ProcedureToothService.php), called inside the procedure service's transaction (session, patient and procedure rows locked, closed-patient rule applied): replaces the whole set; an unchanged set is a harmless no-op; any change needs a **planned** procedure in a planned or in-progress session, otherwise it is refused; every new tooth must exist in the catalog; one bad tooth rolls the whole call (and a new procedure with it) back. Audit `procedure_tooth.added` and `procedure_tooth.removed`, one per tooth, **procedure and tooth ids only**; an audit failure rolls the change back. A change to the teeth alone is audited as teeth, not as a procedure update.
- **HTTP:** `GET` and `PUT .../treatment-sessions/{session}/procedures/{procedure}/teeth` (names `clinic.procedure_teeth.show` and `.update`; no delete route; private, no-store). The procedure detail adds `teeth_list` (only with tooth view), an `abilities.teeth` flag (procedure update permission, tooth create or update, open patient, planned procedure in an open session); the procedure list adds `tooth_codes` (only with tooth view); the options add the 52-tooth catalog (only with tooth view) and each plan item's tooth, for preselection.
- Small additive changes to the closed 079 controller, service, request, policy and routes, as decision 6 and 7 need; the 079 tests still pass.

Evidence:
- [ProcedureToothAccessTest](../../tests/Feature/ProcedureToothAccessTest.php): 5 tests pass: teeth on create and update, replace-all, no-op, audit by id only without notes or codes, list codes and detail; about ten invalid inputs, an unknown tooth rolling back a create, frozen after perform, void keeps teeth; each of the three permissions opening only its own change (add needs create, remove needs update, mixed needs both, view alone reads), other clinic denied, closed patient refused, audit-failure rollback; options and detail without tooth view show no teeth.
- Related suites pass: 079 access 8, 078 access 9, plan item access, permission and role matrix tests (the one old-path error in `PermissionCatalogGuardMigrationTest` is the known one).
- **Full PHP suite** (before two type-only edits): 1533 tests, 1433 passed, 29254 assertions; the 96 old-path errors as before and the 4 `AdministratorBaselineTest` failures from another process's edit; nothing involves 080. After the type edits the 13 procedure access tests were re-run and pass; PHPStan 0 errors and Pint clean on my own files only.
- Not done: the Teeth chooser and its Dari and Pashto text, the clinic's own numbering labels (Step 5); the development database was not touched.

## Step 4 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 4"**: checkpoints 06 Validation, 07 Service, 08 Authorization, 09 Audit and 10 HTTP are accepted on the evidence above, including the small additive changes to the closed 079 controller, service, request, policy and routes. 11 Listing and 12 Search (the tooth codes on the procedure list) stay open until Step 6. Step 5 (the Teeth chooser in the procedure form) has not started and waits for "Start Step 5".

## Step 5 evidence | 20 December 2026

Built (checkpoints 16 React UI and 20 Localization; no new page and no new sidebar link):
- The Teeth part of [procedures-section.tsx](../../resources/js/components/treatment-sessions/procedures-section.tsx), the Procedures section inside the session panel built in 079:
  - **List:** each procedure shows its teeth ("Teeth: 24, 25").
  - **Detail:** a Teeth line (codes, tooth name as tooltip) or "No teeth."
  - **Form:** a **Teeth** chooser with one checkbox per tooth, in two groups (Permanent teeth, Primary teeth). It appears in Add procedure and Edit procedure only for someone who may set the teeth and only while the procedure is planned. Choosing a plan item preselects the item's tooth when none is chosen yet (not forced; zero teeth is allowed).
  - **Save:** Add sends the chosen set; Edit sends the set only when it changed, and "Nothing to change." appears if nothing did. The server's refusals show inline.
  - Everyone without tooth view sees no tooth element at all.
- **Numbering labels:** the server now labels each tooth (options, procedure detail, teeth call, list codes) with the clinic's own numbering system from its settings (FDI by default, Universal or Palmer when the clinic chose them), next to the FDI `tooth_code`. Small additive changes to the 079 controller (also `can_add_teeth` in the options).
- Dari and Pashto: 5 missing keys added to each of `lang/fa-AF.json` and `lang/ps-AF.json` (Teeth was already present in one; No teeth., Permanent teeth, Primary teeth and the two new server messages), **machine-drafted and needing native review**. Right to left follows the existing dialog direction; codes use `bdi`.

Evidence:
- [treatment-sessions.test.tsx](../../tests/frontend/treatment-sessions.test.tsx): 20 tests pass (15 before, 5 new): teeth shown in list and detail; no tooth element without tooth view; add with plan-item preselection and the exact posted set; edit sends teeth only when changed, no chooser without the ability; server refusal shown inline.
- [ProcedureToothAccessTest](../../tests/Feature/ProcedureToothAccessTest.php): 6 tests pass (one new: labels follow the clinic's numbering system, FDI by default, then Universal).
- Full Vitest: 78 files, 368 tests pass; `tsc --noEmit` clean; `npm run build` ok.
- **Full PHP suite** (before one last type-only edit of the list query): 1534 tests, 1434 passed, 29268 assertions; the 96 old-path errors as before and the 4 `AdministratorBaselineTest` failures from another process's edit. After the edit the 23 procedure and session access tests pass, PHPStan 0 errors, Pint clean (own files only).
- Not verified in a real browser (dev database not migrated to 078 to 080); Dari and Pashto wording needs native review.

## Step 5 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 5"**: checkpoints 16 React UI and 20 Localization are accepted on the evidence above. The Dari and Pashto strings still need native review and the screen has not been seen in a real browser (both stay open items). Step 6 (full runs, sheet-test mapping, N/A for 19 Delete / restore and 21 Exports, ticks for 11 to 15, 17, 18, 22, 23) has not started and waits for "Start Step 6".

## Step 6 evidence | 20 December 2026

**Sheet test mapped to passing tests** (all in `tests/Feature` unless noted). The sheet asks for one test, "valid create succeeds and is audited"; I added the rest:
| Test | Passing test |
|---|---|
| Valid create succeeds and is audited | `ProcedureToothAccessTest::test_teeth_ride_on_create_and_update_are_replaced_as_a_set_and_are_audited_by_id_only` (audit `procedure_tooth.added` and `.removed`, tooth ids only) and `ProcedureToothSchemaTest::test_a_planned_procedure_takes_teeth_once_each_and_the_model_and_factory_work` |
| Other clinic's procedure, unknown tooth, repeated tooth, bad values rejected | `ProcedureToothSchemaTest::test_invalid_values_and_foreign_links_are_rejected` (database) and `ProcedureToothAccessTest::test_bad_tooth_input_and_frozen_procedures_are_refused` (service) |
| Teeth frozen after perform, void; draft removal only while planned; never edited | `ProcedureToothSchemaTest::test_links_are_draft_data_only_while_the_procedure_is_planned_in_an_open_session` and `..._bad_tooth_input_and_frozen_procedures_...` |
| Each permission opens only its own change; other clinic denied | `ProcedureToothAccessTest::test_each_tooth_permission_opens_only_its_own_change` |
| Closed patients and audit-failure rollback | `ProcedureToothAccessTest::test_closed_patients_and_audit_failures_leave_teeth_unchanged` |
| Labels follow the clinic's numbering; options and detail without tooth view | `test_teeth_are_labelled_with_the_clinics_own_numbering_system` and `test_options_offer_the_tooth_catalog_...` |
| Model, parents, down() | `ProcedureToothSchemaTest` (6 tests) |
| Seeder | `SessionProcedureDemoSeederTest` (4 tests, now with 8 links and audits) |
| Screen | `tests/frontend/treatment-sessions.test.tsx` (5 tooth tests) |

**Runs (this step, no code changed since Step 5):** `ProcedureToothSchemaTest` 6 (66 assertions), `ProcedureToothAccessTest` 6 (145), `SessionProcedureDemoSeederTest` 4 (35), 079 `SessionProcedureAccessTest` 8 (307), page Vitest file 20; all pass. Last full PHP suite: 1534 tests, 1434 passed, 29268 assertions; 96 old-path errors as before and the 4 `AdministratorBaselineTest` failures from another process's edit; none involve 080 (one type-only edit after it was re-checked with the 23 session and procedure access tests). Full Vitest 78 files, 368 tests; `tsc` clean; build ok; PHPStan and Pint clean on my own files.

**Checkpoint proposals, by evidence:**
- **11 Listing, 12 Search:** the teeth show with their procedure (the procedure list returns `tooth_codes`, the detail returns the tooth list, a call lists a procedure's teeth). Teeth have no list of their own: the procedure list's search by service code or name is unchanged. Proposed as done for this scope: tooth_codes in the list, tested in the lifecycle and numbering tests.
- **13 Sorting, 14 Filtering, 15 Pagination: N/A (needs your "Confirm N/A").** Reason: approved decision 7: there is no separate list of procedure teeth to sort, filter or page; a procedure has at most 52 teeth, shown inside its procedure.
- **17 Create, 18 Update:** adding teeth (create) and replacing the set while planned (update) are built, audited and tested in service, HTTP and screen.
- **19 Delete / restore: N/A (needs your "Confirm N/A").** Reason: approved decision 2: removing a tooth is draft editing while the procedure is planned (allowed by approval, audited as `procedure_tooth.removed`, not a soft delete); after perform, sign or void the database refuses every delete, and there is no delete or restore route, button or permission. A wrong set on a performed procedure means voiding the procedure.
- **21 Exports: N/A (needs your "Confirm N/A").** Reason: the sheet lists no export and Step 2 approved none; tooth links leave the screen only with their procedure (a report or invoice belongs to its own table).
- **22 Automated tests:** the list above.
- **23 Acceptance tests:** the sheet's test passes, with the additions.
- **24 Close:** Step 7.

Not verified: the screen in a real browser; Dari and Pashto wording; PostgreSQL (waiver at close).

## Step 6 acceptance recorded on 20 December 2026

The owner replied **"Confirm N/A and accept"**: 13 Sorting, 14 Filtering, 15 Pagination, 19 Delete / restore and 21 Exports are N/A for the reasons written above, and 11, 12, 17, 18, 22 and 23 are accepted on the evidence above. Open and carried to close: PostgreSQL waiver, native review of Dari and Pashto, no real-browser check, and the AdministratorBaseline failures in another process's area. Step 7 (close, 24) has not started and waits for "Approve and close".

## Close recorded on 20 December 2026

The owner replied **"Approve and close"**. Table 080 `procedure_teeth` is closed: checkpoints 01 to 24 are done (13, 14, 15, 19 and 21 N/A). **PostgreSQL waiver:** the migration and triggers are SQLite only and refuse other databases; a PostgreSQL port was not built or run, recorded as the owner's decision (as for 064 to 079). **Carried forward, not closed by this table:** the real development database still lacks migrations 062 to 080, the permission sync, the role sync and the demo seeders (backup and the owner's word first); native review of Dari and Pashto text (and older 077/078 server messages missing from both language files); no real-browser check of the 075 to 080 screens; the final owner sign-off of `teeth` (read-only catalog) and `clinic_services` was never recorded; the 96 old-path test errors; the `AdministratorBaselineTest` failures caused by another process's edits; tables 060 and 062 stay open on PostgreSQL. Table 81 `financial_accounts` is not opened and waits for "Open 81".

## Questions for the owner (step 2)

1. Approve the sheet's three columns plus `created_by` and `created_at`, with no status and no history table? (1)
2. Approve draft deletion of a tooth link only while the procedure is planned, frozen and undeletable afterwards? (2)
3. Approve zero teeth allowed, no forced tooth from the plan item? (3)
4. Approve any of the 52 teeth for any patient? (4)
5. Approve the three permissions and view-only dentist role? (5)
6. Approve the service rules and audit events? (6)
7. Approve the Teeth chooser inside the procedure form instead of a new page? (7)
8. Approve leaving surfaces, tooth history and invoice links to their own tables? (8)
9. Approve the demo-only seeder, folder and PostgreSQL waiver at close? (9)

Reply "Approve as recommended" or give changes. Nothing is built until you approve.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting (N/A) | [x] 14 Filtering (N/A) | [x] 15 Pagination (N/A) | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

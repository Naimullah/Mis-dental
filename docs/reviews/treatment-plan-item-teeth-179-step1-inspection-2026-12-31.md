# 179 treatment_plan_item_teeth | Step 1 inspection | 31 December 2026

Sheet: R3.1 · S05 Treatment plans, sessions & procedures · size S (1 day, working day 330) · **protected** lifecycle (no routine soft delete of signed, posted or evidentiary rows; correction, reversal, void or archival through approved actions; draft deletion only if explicitly approved). Needs: `teeth`, `treatment_plan_items`. Used later by: no other table. Next table: 180 `prescriptions`.

Status: **Closed on 31 December 2026.** 01 to 24 done (13, 14, 15, 19 and 21 N/A).

## Existing work

Not built, not partly built.

- **New app:** no migration, model, factory, seeder, route, controller, service, page, test, permission or translation for `treatment_plan_item_teeth` (searched `app`, `database`, `routes`, `resources/js`, `tests`, `config`, `lang`, `docs`, git history). The only mention is the [077 record](treatment-plan-items-077-step1-inspection-2026-12-20.md), which left the table for later.
- **Other sessions:** no session in the session list is named for table 179. The development database has no such table.
- **Uncommitted work in the folder** (tables 174, 175 and 178) does not build this table. It does change files that 179 would also change: `Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `lang/fa-AF.json`, `lang/ps-AF.json`, `DemoDataSeeder.php`, `config/role-permission-matrix.php` and `RolePermissionMatrixSync.php`.

## Legacy check

**No matching table, so there are no legacy fields to list.** Searched the code, migrations and docs of `D:\dental\dentalMIS`, and read both local SQLite files: `database.sqlite` (11 tables) and `p03_dev.sqlite` (47 tables) have no tooth, plan or treatment table. External databases were not inspected.

The design catalog `D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` (line 1478) lists only `plan_item_id` (BIGINT PK) and `tooth_id` (BIGINT PK). Your sheet adds `clinic_id`.

## Dependencies (read-only checks of the development database)

| Parent | State | Written sign-off |
|---|---|---|
| `treatment_plan_items` | Exists, 0 rows. `UNIQUE (clinic_id, id)`; states proposed, accepted, done, cancelled; no deletes | **Yes:** closed 20 December, "Approve and close" (PostgreSQL waived) |
| `teeth` | Exists, 52 rows (32 permanent, 20 primary); identity fixed, no deletes | **None on record.** Tables 080, 085, 152 and 178 went ahead with the gap, each by its own approval |

Closest existing pattern: [procedure_teeth (080)](procedure-teeth-080-step1-inspection-2026-12-20.md), the same two-key tooth link on a session procedure.

Baseline: the treatment plan, plan item, session procedure and procedure teeth tests selected by `TreatmentPlanItem|ProcedureTooth|SessionProcedure|TreatmentPlanAccess|TreatmentPlanSchema` pass on in-memory SQLite, **66 tests, 1,851 assertions**, on the working tree as it is (uncommitted work included). No table 179 code was tested.

## What the existing code means for this table

1. **A plan item reaches at most one tooth today**, through `diagnoses.tooth_id`. This table lets an item cover several teeth (a bridge, two extractions).
2. **Plan content is frozen once the plan leaves draft.** An item's service, fee, currency and priority change only while the item is proposed and its plan is draft. Teeth are part of what the patient accepts.
3. **A new plan version copies the open items** (`TreatmentPlanItemService::copyOpen`). Unless teeth are copied there too, a new version silently loses them.
4. **Item edit refuses an empty change** ("Nothing to change") and the request refuses unknown fields, so both need to learn `tooth_ids`.
5. **The session procedure form preselects the diagnosis tooth** of the chosen item. It does not know about item teeth.
6. **`clinic_admin` holds `clinic.*`**, so new permissions reach that role at the next role sync unless excluded.

## Proposed columns

| Column | Type | Rule |
|---|---|---|
| `plan_item_id` | BIGINT, required, PK part [proposed, confirm] | with `clinic_id` a composite FK to `treatment_plan_items (clinic_id, id)`, restrict |
| `tooth_id` | BIGINT, required, PK part [proposed, confirm] | FK `teeth.id`, restrict |
| `clinic_id` | BIGINT, required [review addition, approve] | FK `clinics.id`; a link can only join an item of its own clinic |
| `created_by` (**my addition**) | BIGINT, required | FK `users.id`; who added the tooth |
| `created_at` (**my addition**) | TIMESTAMPTZ, required | UTC text in SQLite |

Primary key `(plan_item_id, tooth_id)`. Indexes: `(tooth_id)`, `(clinic_id, plan_item_id)`, `(created_by)`. No `id`, no `updated_at`, no `deleted_at`, no status.

## Allowed changes (protected lifecycle)

| Situation | Add | Remove | Edit a row |
|---|---|---|---|
| Item proposed **and** its plan draft | yes | yes (needs your draft-deletion approval, question 3) | never |
| Plan proposed or later, or item accepted, done or cancelled | no | no | never |
| New plan version | open items' teeth are copied to the new items | old links stay | never |

Database triggers enforce the table above. `down()` refuses while rows exist. The migration is additive, SQLite only, in `database/migrations/treatment/`.

## Proposed build (only after approval)

- **Schema:** migration, model (refuses update), factory, demo seed (local and testing) adding teeth to demo items while their plan is still draft.
- **Service:** inside the item service's transaction, with the plan and patient already locked; the screen sends the whole tooth set; signed audit `treatment_plan_item_tooth.added` and `.removed`, ids only; an audit failure rolls back.
- **Permissions:** `clinic.treatment_plan_item_teeth.view`, `.create` (add), `.update` (remove); High, branch-scoped, default deny, on top of the item's own permissions.
- **HTTP and screen:** `tooth_ids` on item create and edit, `GET` and `PUT .../items/{item}/teeth`, no delete route; a Teeth chooser inside the item form, labelled with the clinic's numbering system; teeth shown in the item list and detail; English, Dari, Pashto, right to left; validation, empty, loading and access-denied states.
- **Changes to closed tables:** 077 service, request, policy, controller, routes, seeder and screen; 079/080 controller and screen if question 7 is yes. All additive.
- **Tests:** the sheet's "valid create succeeds and is audited", plus other clinic, unknown or repeated tooth, freeze rules, copy on new version, each permission, closed patient, audit rollback, screen.
- **Likely N/A at close:** sorting, filtering, pagination, delete/restore, exports (at most 52 teeth, shown inside their item).

## Questions for you

1. **Columns.** Confirm `plan_item_id` and `tooth_id` as defined, approve `clinic_id`, and add `created_by` and `created_at`? *Recommended: yes.*
2. **`teeth` sign-off.** Build on `teeth` although no written sign-off exists, for table 179 only? *Recommended: yes.*
3. **Draft deletion.** Allow removing a tooth only while the item is proposed and its plan is draft, audited, and freeze everything afterwards? *Recommended: yes. Without it a wrongly picked tooth means cancelling the whole item.*
4. **How many teeth.** Zero or more, none required, any of the 52 teeth for any patient, no tooth twice on one item? *Recommended: yes.*
5. **Diagnosis tooth.** Preselect the diagnosis tooth in the form but do not force it? *Recommended: yes.*
6. **New versions.** Copy teeth with the copied items as part of the plan action, without asking the actor for a tooth permission? *Recommended: yes.*
7. **Session procedures.** Preselect the item's teeth in the procedure form (falling back to the diagnosis tooth), still not forced? *Recommended: yes. It changes the closed 079/080 screen and controller slightly.*
8. **Who and permissions.** The three permissions above; adding and removing also need the item's create or update permission, so only the plan's primary dentist does it; closed patients refused; `dentist` role gets view only; no role sync now; `clinic_admin` gets them through `clinic.*` at the next sync? *Recommended: yes.*
9. **Fee.** Keep the item's fee as one typed amount, not multiplied by the number of teeth? *Recommended: yes.*
10. **Shared files.** Build on top of the uncommitted 174, 175 and 178 work, adding only my own lines to the shared files and committing nothing? *Recommended: yes. Alternative: wait until that work is committed.*

Reply "Approve 179 as recommended" or give changes.

## Written approval, 31 December 2026

The owner replied **"Approve 179 as recommended"**. All ten recommendations are approved, including the columns, draft deletion of a tooth link (question 3) and building on `teeth` without a recorded sign-off (table 179 only). 01 and 02 are accepted.

## Build and test results, 31 December 2026

**Built** (nothing committed):
- New: the [migration](../../database/migrations/treatment/2026_12_31_220000_create_treatment_plan_item_teeth_table.php), [model](../../app/Models/TreatmentPlans/TreatmentPlanItemTooth.php), [factory](../../database/factories/TreatmentPlans/TreatmentPlanItemToothFactory.php), [service](../../app/Services/TreatmentPlans/TreatmentPlanItemToothService.php), [teeth chooser](../../resources/js/components/teeth-chooser.tsx) and [schema test](../../tests/Feature/TreatmentPlanItemToothSchemaTest.php).
- Changed for this table: the item service, request, policy, controller, model, routes, demo seeder and plan page (077); the session procedure options and form (079/080, question 7; the form now uses the shared chooser); `Permission.php`, `config/permissions.php`, `config/role-permission-matrix.php` (dentist: view only); item access, demo seeder and screen tests. One 077 assertion gained the new `teeth` ability key.
- Not changed: language files (every text used already exists in Dari and Pashto), `bootstrap/app.php` (the route names fall under `clinic.treatment_plan_items.*`), `DemoDataSeeder`.

**Results:**

| Check | Result |
|---|---|
| PHP, `TreatmentPlan|ProcedureTooth|SessionProcedure|RolePermission|PermissionCatalog` | 92 of 92 pass, 2,349 assertions (in-memory SQLite) |
| Vitest, plan and session screens | 35 of 35 pass |
| Vitest, full | 846 of 847. The failure is `master-data-pages.test.tsx`, "offers translations only with the translation permission" (identity document types), outside this table |
| TypeScript, build, Pint, PHPStan (table 179 PHP files) | pass |
| **PHP, full suite** | **No clean run.** Other work was writing in this folder during the runs. The last completed run had 1,975 passed, 0 assertion failures and 383 errors, all one undefined prescription permission constant. A run on a frozen copy was stopped before it gave output |

**Not verified:** the screen in a real browser; PostgreSQL (the migration refuses it); Dari and Pashto wording by a native speaker. The development database was not touched: it has no table 179, no new permissions and no demo rows.

**Seen, not changed:** the 077 item edit form loads its choices from an endpoint that needs the item *create* permission, so a user with update but not create cannot open it.

**Checkpoints for your acceptance:** 03 to 12, 16 to 18, 20, 22 and 23. **N/A:** 13 sorting, 14 filtering, 15 pagination (at most 52 teeth, shown inside their item; the item list keeps its own); 19 delete/restore (removal is draft editing, approved in question 3; no delete route or restore); 21 exports (none asked). 24 Close needs your sign-off and the PostgreSQL waiver.

## Close recorded on 31 December 2026

The owner replied **"Approve and close"**. Checkpoints 03 to 12, 16 to 18, 20 and 22 to 24 are accepted on the results above; 13, 14, 15, 19 and 21 are N/A for the reasons written above. Table 179 `treatment_plan_item_teeth` is closed.

**PostgreSQL waiver:** the migration and triggers are SQLite only and refuse other databases; no PostgreSQL port was built or run.

**Carried forward, not closed by this table:** no clean full PHP run (other work was writing in this folder); the one identity-document-types frontend failure; no real-browser check; native review of Dari and Pashto; the development database still needs a backup and your word before this migration, the permission sync, role sync and demo seeding; the item edit form needs the create permission to load its choices (077); `teeth` still has no recorded sign-off. Committed afterwards on your word, with only this table's lines from `Permission.php`, `config/permissions.php` and `config/role-permission-matrix.php`; other tables' lines in those files stay uncommitted. Table 180 was not opened by this session.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting (N/A) | [x] 14 Filtering (N/A) | [x] 15 Pagination (N/A) | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

# 184 patient_document_teeth | Step 1 inspection | 31 December 2026

Sheet: R3.1 · S06 Prescriptions, safety and patient documents · size S (1 day, working day 343) · **protected** lifecycle. Needs: `teeth`. Used later by: no other table. Next table: 185 `medicines`.

Status: **Accepted and closed on SQLite, 31 December 2026.** The sections up to "Questions for you" describe the state at inspection.

## Existing work

Not built, not partly built.

- No migration, model, factory, seeder, route, controller, service, page, test, permission or translation for `patient_document_teeth` in `app`, `database`, `routes`, `resources/js`, `tests` or git history. The only mention is the [183 record](patient-documents-183-step1-inspection-2026-12-31.md), which says not to implement 184 there.
- No session in the session list is named for table 184, and the development database has no such table.

## Legacy check

**No matching table, so there are no legacy fields to list.** The code, database files and reference folder of `D:\dental\dentalMIS` have no tooth or clinical document table. Both local SQLite files were read read-only (`database.sqlite` 10 tables, `p03_dev.sqlite` 46). External databases were not inspected.

The design catalog `D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` (line 1502) lists only `document_id` (**BIGINT** PK, FK `patient_documents.id`) and `tooth_id` (BIGINT PK, FK `teeth.id`).

## Dependencies

| Parent | State | Written sign-off |
|---|---|---|
| `patient_documents` (183) | [Migration](../../database/migrations/patients/2026_12_31_233000_create_patient_documents_table.php), model, service and screen exist. **Uncommitted**, and **not migrated into the development database** (only an old index of the same name is there) | **Yes, SQLite only:** "Accept and close 183 on SQLite" |
| `teeth` | Exists, 52 rows; identity cannot change, deletes refused | **None on record.** Tables 080, 085, 152, 178 and 179 each went ahead by their own approval |
| `clinics` | Exists | Yes |

The sheet lists only `teeth` under "Needs", but `patient_documents` is also required.

Baseline on the working tree as it is: `PatientDocumentTest` and the `TreatmentPlanItemTooth` tests pass on in-memory SQLite, **13 tests, 268 assertions**. No full suite run.

## What the existing code means for this table

1. **`patient_documents.id` is an integer.** The sheet's `document_id VARCHAR(160)` cannot be a matching foreign key to it.
2. **A document is never edited.** It goes from active to `superseded` or `entered_in_error`, both final, and rows are never deleted (database triggers). There is no draft state.
3. **A correction is a new document** (supersede uploads a replacement file). Its teeth must be carried to the replacement or they are lost.
4. **`patient_documents` has no `UNIQUE (clinic_id, id)`.** A composite foreign key that keeps a link inside its own clinic needs that unique index added.
5. **The upload request refuses unknown fields**, so it must learn `tooth_ids`.
6. **Clinical document permissions are explicit grants only**: `clinic.*` does not give them ([role sync](../../app/Services/RolePermissions/RolePermissionMatrixSync.php#L54)).
7. A shared [teeth chooser](../../resources/js/components/teeth-chooser.tsx) and clinic tooth numbering already exist from 179.

## Proposed columns

| Column | Type | Rule |
|---|---|---|
| `document_id` | **BIGINT**, required, PK part [sheet says VARCHAR(160), see question 1] | with `clinic_id` a composite FK to `patient_documents (clinic_id, id)`, restrict |
| `tooth_id` | BIGINT, required, PK part [proposed, confirm] | FK `teeth.id`, restrict |
| `clinic_id` | BIGINT, required [review addition, approve] | FK `clinics.id` |
| `created_by` (**my addition**) | BIGINT, required | FK `users.id`; who tagged the tooth |
| `created_at` (**my addition**) | TIMESTAMPTZ, required | UTC text in SQLite |

Primary key `(document_id, tooth_id)`. Indexes: `(tooth_id)`, `(clinic_id, document_id)`, `(created_by)`. No `id`, `updated_at`, `deleted_at` or status. A link takes its history from its document.

## Allowed changes (protected lifecycle)

| Situation | Add | Remove | Edit a row |
|---|---|---|---|
| At upload or supersede (new document) | yes | no | never |
| Later, document active | yes (question 4) | no | never |
| Document superseded or entered in error | no | no | never |

A wrong tooth is corrected by superseding the document (upload the file again, choose the right teeth) or marking it entered in error. Old links stay visible with their document. Database triggers enforce this, including against `INSERT OR REPLACE`. `down()` refuses while rows exist.

## Proposed build (only after approval)

- **Schema:** one additive SQLite migration in `database/migrations/patients/`: add `UNIQUE (clinic_id, id)` on `patient_documents`, create the table and triggers; model (refuses update and delete), factory, synthetic demo seed for local and testing.
- **Service:** inside `PatientDocumentService`'s transaction, with the patient and document scope already checked; signed audit `patient_document_tooth.added` with ids only; an audit failure rolls back the upload and its file.
- **Permissions:** `clinic.patient_document_teeth.view`, `.create`, `.update`; High sensitivity, default deny, explicit grants only.
- **HTTP and screen:** `tooth_ids` on upload and supersede, one new `PATCH .../clinical-documents/{document}/teeth` to add missing teeth, no delete route; teeth chooser inside the upload form; teeth on each document card; English, Dari, Pashto, right to left; validation, empty, loading and denied states.
- **Changes to the closed table 183:** its service, request, policy, controller, routes, screen, demo seeder, and the one unique index. All additive.
- **Tests:** "valid create succeeds and is audited", plus other clinic, patient or branch, unknown or repeated tooth, no update or delete in the database, inactive document, carry to replacement, each permission, audit rollback, screen.
- **Likely N/A at close:** sorting, filtering, pagination (the document list keeps its own), delete/restore, exports. Search: the document search would also match tooth numbers.

## Questions for you

1. **Type of `document_id`.** Use BIGINT instead of the sheet's VARCHAR(160), to match `patient_documents.id` and the design catalog? *Recommended: yes. Text could not be enforced as a foreign key to an integer ID.*
2. **Other columns.** Confirm `tooth_id`, approve `clinic_id`, add `created_by` and `created_at`, and add `UNIQUE (clinic_id, id)` to `patient_documents`? *Recommended: yes.*
3. **`teeth` sign-off.** Build on `teeth` although no written sign-off exists, for table 184 only? *Recommended: yes.*
4. **Adding later.** May teeth be added to an active document after upload (the "update" permission), but never removed? *Recommended: yes. The alternative, choosing teeth only at upload, leaves existing documents untaggable without uploading them again.*
5. **No removal.** No draft deletion; a wrong tooth is fixed by superseding or marking entered in error? *Recommended: yes. Documents have no draft state.*
6. **Which teeth.** Zero or more, none required, any document type, any of the 52 teeth, no tooth twice on one document? *Recommended: yes.*
7. **Supersede.** Preselect the old document's teeth for the replacement; an actor without tooth create permission gets them copied unchanged? *Recommended: yes.*
8. **Who and permissions.** The three permissions above, each on top of the document's own: view needs document view; create needs document upload; update (adding later) needs document update. No role gets them by default, `clinic_admin` included, and no role sync now? *Recommended: yes, the same as 183.*
9. **Shared files.** Build on top of the uncommitted work of 183 and the other tables, adding only my own lines and committing nothing? *Recommended: yes. Alternative: wait until that work is committed.*

Reply "Approve 184 as recommended" or give changes.

## Written approval, 31 December 2026

The owner replied **"Approve 184"**, taken as approval of all nine recommendations above, including BIGINT `document_id`, the added columns and unique index, and building on `teeth` without a recorded sign-off (table 184 only).

## Build and test results

**Built** (nothing committed):
- New: the [migration](../../database/migrations/patients/2026_12_31_234000_create_patient_document_teeth_table.php), [model](../../app/Models/Patients/PatientDocumentTooth.php), [factory](../../database/factories/Patients/PatientDocumentToothFactory.php), [service](../../app/Services/Patients/PatientDocumentToothService.php), [demo seeder](../../database/seeders/Patients/DemoPatientDocumentToothSeeder.php) and [tests](../../tests/Feature/PatientDocumentToothTest.php).
- Added to for this table: the 183 service, request, policy, controller, screen and screen test; `routes/patients.php`, `Permission.php`, `config/permissions.php`, `RolePermissionMatrixSync.php`, `DemoDataSeeder.php`, and two strings each in `lang/fa-AF.json` and `lang/ps-AF.json`.
- One detail beyond question 8: tagging at upload also needs the tooth **view** permission, as for table 179.
- The demo seeder tags tooth 11 only if a demo user holds the permissions; no role gets them by default.

| Check | Result |
|---|---|
| PHP, `PatientDocument\|TreatmentPlanItemTooth\|RolePermission\|PermissionCatalog\|PatientRegistryTest\|PatientAccessHttp` | 73 of 73 pass, 1,373 assertions (in-memory SQLite) |
| PHP, `PatientDocument` (rerun after final test tidy-up) | 20 of 20 pass, 343 assertions, 10 of them new |
| PHP, full suite | No clean run at close. The first run was invalid (1,751 errors, all `VIEW_MEDICINES` undefined while table 185 was being written in this folder). The rerun was also invalid: 2,410 tests, 1,194 passed, 1,214 errors, all `VIEW_INGREDIENTS` undefined, again from other work in progress |
| Vitest, full | 873 of 874. The failure is `master-data-pages.test.tsx` "offers translations only with the translation permission" (identity document types), already recorded under 179 |
| TypeScript, Pint, PHPStan (table 184 PHP files), Git whitespace | pass |

**Not verified:** the screen in a real browser; a production asset build; PostgreSQL (the migration refuses it); the two new Dari and Pashto strings by a native speaker. The development database was not touched: it still needs a backup and your word before the 183 and 184 migrations, the permission sync and demo seeding.

**Checkpoints for your acceptance:** 03 to 12, 16 to 18, 20, 22 and 23. **N/A:** 13 sorting, 14 filtering, 15 pagination (teeth are shown on their document; the document list keeps its own); 19 delete/restore (links are retained); 21 exports (none asked). 24 Close needs your sign-off.

## Close recorded on 31 December 2026

The owner wrote **"Accept and close 184 on SQLite"**. Checkpoints 03 to 12, 16 to 18, 20 and 22 to 24 are accepted on the results above; 13, 14, 15, 19 and 21 are N/A for the reasons written above. Table 184 `patient_document_teeth` is closed. PostgreSQL was not built or run.

**Carried forward, not closed by this table:** no clean full PHP run; the one identity-document-types frontend failure; no real-browser check; native review of the two new Dari and Pashto strings; the development database still needs a backup and your word before the 183 and 184 migrations, permission sync and demo seeding; `teeth` still has no recorded sign-off. The work is uncommitted. Table 185 was not opened by this session.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting (N/A) | [x] 14 Filtering (N/A) | [x] 15 Pagination (N/A) | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

# 079 session_procedures | Step 1 inspection | 20 December 2026

Sheet: R1.6, S05 Treatment plans, sessions & procedures, size L (4 days, working days 126-129), **protected** lifecycle (no routine soft delete of signed, posted or evidentiary rows; correction, reversal or void through approved actions; draft deletion only if explicitly approved). Needs: clinic_services, clinics, currencies, treatment_plan_items, treatment_sessions. Used later by: procedure_teeth (80), invoice_items, doctor_commission_entries, treatment_material_usages, patient_tooth_events. Next table after this one: 80 procedure_teeth.

Status: Closed on 20 December 2026. 01 to 24 done (19 and 21 N/A).

## Findings

**New app.** No migration, model, route, service, page, factory, seeder, permission or translation for `session_procedures` (searched app, database, routes, resources, config, tests, lang and docs). The only hits are the forward references that already expect this table:
- [TreatmentSessionService](../../app/Services/TreatmentPlans/TreatmentSessionService.php) (078, closed today) refuses to cancel a session while `session_procedures` has rows for it, and fails closed if the table exists with an unknown shape. It is tested with a fictional table in `TreatmentSessionAccessTest::test_closed_patients_audit_failures_and_recorded_procedures`.
- The two 078 notes that say "table 79".

**Legacy app (`D:\dental\dentalMIS`).** No session procedure, visit procedure or treatment table, model, migration or page (searched database, app, docs and lang). Nothing to carry over.

**v5 documentation** lists the table with the sheet's 11 fields and these differences:

| Field | v5 documentation | Your sheet |
|---|---|---|
| `actual_fee` | NUMERIC(18,4) | NUMERIC(19,4) |
| `performed_at` | TIMESTAMPTZ **NULL** | TIMESTAMPTZ **required** |
| `status` | VARCHAR(24) | VARCHAR(40) |

I follow the sheet (the newer instruction). v5 suggests only "scoped clinical workflow; create, read and correct with explicit grants, audit and retention safeguards; no unrestricted CRUD". Its "Localization review": preserve the original clinical language; translate the screen only.

**Dependencies (are they signed off?):**

| Needed table | State | Useful for this table |
|---|---|---|
| `clinics` | closed earlier | `id` |
| `currencies` | closed (reference-data block) | key `code`; `minor_units` (decimal places) and `is_active` |
| `clinic_services` | accepted in the services block, but **no final sign-off record was found** (same as in 065, 077) | `UNIQUE (clinic_id, id)`; `is_active`; no branch column |
| `treatment_plan_items` (077) | **closed today** | `UNIQUE (clinic_id, id)`, `(clinic_id, plan_id, id)`, `(clinic_id, patient_id, id)`; states proposed, accepted, done, cancelled; `estimated_fee` and `currency_code`; one currency per plan |
| `treatment_sessions` (078) | **closed today** | `UNIQUE (clinic_id, id)`, `(clinic_id, branch_id, id)`, `(clinic_id, patient_id, id)`; states planned, in_progress, completed, signed, cancelled; own dentist; `plan_id` optional |

The 096 old-path test errors and the unrelated failures of other processes are not touched by this table.

**What the sheet gives, and what I would add.** The 11 sheet columns are `id`, `clinic_id`, `session_id`, `plan_item_id` (optional), `clinic_service_id`, `actual_fee`, `currency_code`, `performed_at`, `status`, `notes`, `created_at`.

**Gaps the sheet leaves open (these need your decisions):**
1. **No branch or patient column.** A procedure belongs to a session, and the session holds the branch and patient. A plan item must be of the same patient and the same plan as the session, but the sheet has no patient column to build a composite key on. I would prove it with a trigger instead of copying columns (decision 4).
2. **No creator, no performer, no signature, no update time.** Signing needs `created_by`, `updated_at`, `signed_at`, `signed_by`. The performing dentist is the session's dentist, so no extra column.
3. **`performed_at` is required but a planned procedure has not been performed yet.** I would keep it required and server-set (decision 2).
4. **"Rounding follows the currency"** (sheet test): the fee must not carry more decimals than the currency's `minor_units`. Refuse the extra decimals (as plan items do) rather than silently round a clinical fee.
5. **"Authoritative pricing snapshot".** `actual_fee` and `currency_code` are the snapshot; they must never be recomputed from the price list later (decision 5).
6. **"Procedure-to-invoice mapping" and "teeth links".** Invoices are later tables; teeth links are table 80. Nothing is built for them now, only keys they can use (decision 9).
7. **The sheet's "update" permission is not enough.** Each state change is a named action (decision 7).
8. **The closed 078 service refuses any cancel when a procedure exists**; with a real table it should refuse only when a performed or signed procedure exists, and cancel the planned ones (decision 3, a small change to a closed table, like decision 3 of 078).

## Proposed design (nothing is built yet)

### Columns (the 11 sheet columns plus 4 additive ones; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity, PK | |
| `clinic_id` | BIGINT, required | FK `clinics` |
| `session_id` | BIGINT, required | composite FK `(clinic_id, session_id)` to `treatment_sessions` |
| `plan_item_id` | BIGINT, optional | composite FK `(clinic_id, plan_item_id)` to `treatment_plan_items`; same patient and plan proved by trigger |
| `clinic_service_id` | BIGINT, required | composite FK `(clinic_id, clinic_service_id)` to `clinic_services` |
| `actual_fee` | NUMERIC(19,4), required | not negative; decimals within the currency |
| `currency_code` | CHAR(3), required | FK `currencies.code`, active |
| `performed_at` | TIMESTAMPTZ (UTC text), required | server time; see decision 2 |
| `status` | VARCHAR(40), required | CHECK planned, performed, signed, entered_in_error |
| `notes` | TEXT, optional | at most 8000, no control characters; clinical text, restricted, never audited or listed |
| `created_at` | required | |
| `created_by`, `updated_at`, `signed_at`, `signed_by` | additive | signature set only when `signed`; `signed_by` is the session's dentist's user |

Indexes: `clinic_id`, `session_id`, `plan_item_id`, `clinic_service_id`, `currency_code`, plus `UNIQUE (clinic_id, id)` and `(clinic_id, session_id, id)` for the later tables. Append-only `session_procedure_events` (status history; a void also stores a required reason of at most 500 characters on its event row, treated like notes). Money is NUMERIC(19,4) text in SQLite, as for plan items.

### States and allowed changes (proposed)
planned → performed or entered_in_error; performed → signed or entered_in_error; signed → entered_in_error (only through void, see below); entered_in_error final.
- **Edit** (planned only): plan item, service, fee, currency, notes. Performed: notes only. Signed or voided: nothing.
- **Perform** sets `performed_at` by the server; **Sign** sets `signed_at` and `signed_by`.
- **Void (entered_in_error)** is the only correction; it keeps the row and its history and needs a reason. A signed procedure can be voided only while its session is not yet signed; a signed session freezes everything (as approved for 078 decision 6; later addenda are separate).

## Decisions I need from you (my recommendation first)

1. **Columns.** The 11 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by` and the append-only `session_procedure_events`; no branch or patient column (taken from the session). *Recommended: yes.*
2. **Follow the sheet over v5** (NUMERIC(19,4), status VARCHAR(40), `performed_at` required). Because a planned procedure has no real time yet, `performed_at` is set by the server when the procedure is created and set again, by the server, when it is performed (the only change to that field). *Recommended: yes. Alternative: make it optional as in v5.*
3. **Session link.** A procedure may be added to a session while it is planned or in progress; it can be performed or signed only while the session is **in progress**; **complete** the session needs no planned procedure left (perform or void it first); **sign** the session needs no performed-but-unsigned procedure (sign them first, one click each); a signed or cancelled session freezes its procedures. Cancelling a session voids its planned procedures in the same transaction and is refused while a performed or signed one exists (small additive change to the closed 078 service and tests, plus the 078 fictional-table test is replaced by the real table). *Recommended: yes.*
4. **Plan item link.** Optional. If given: the session must have a plan, the item is of that plan, of the same patient and **accepted** (plan in progress), and its service and currency match (the fee may differ from the estimate; that is the point of "actual"). A procedure without a plan item is allowed (an unplanned treatment). Same-patient and same-plan are proved by a trigger. The item stays as it is; marking it **done** remains its own 077 action. A small additive change to the 077 service: an item cannot be cancelled while a non-voided procedure uses it. *Recommended: yes.*
5. **Pricing snapshot and rounding.** Service must be active at the clinic; currency active; fee not negative with at most the currency's decimals (extra decimals are refused, never rounded); **one currency per session** (all non-voided procedures); the fee is typed or taken from the current price list by a button (like plan items) and **frozen once performed**: a price list change never touches it. Fees are never audited. *Recommended: yes.*
6. **Voiding.** Void needs its own permission and a written reason; signed procedures are voided only while the session is not signed. No deletion at all: a mistaken planned procedure is voided. *Recommended: yes.*
7. **Permissions** (High, branch-scoped, default deny): `clinic.session_procedures.view|create|update|perform|sign|void`. Perform and sign only by the **session's own dentist**; create and update by the permission holders; void by the void permission. Dentist role gets **view only** in the matrix (as before); no role is synced. Closed patients (deceased, merged): refused everything except void of a planned one. *Recommended: yes.*
8. **Visibility, screen and audit.** Branch-only through the session. **No new page**: a Procedures section inside the session detail panel on the existing sessions page (like items inside plans), one named button per action (Add procedure, Save, Perform, Sign, Void), history, Dari and Pashto text, RTL, validation, empty, loading and access-denied states. Responses with notes are `no-store`; notes and fees are never audited, listed or in URLs; audit events carry ids, status and field names only (`session_procedure.created|updated|performed|signed|voided`); audit failure rolls the write back. *Recommended: yes.*
9. **Not built here.** Teeth links (80), invoice mapping, commissions, material usage and tooth events come with their own tables; I only leave `UNIQUE (clinic_id, id)` and `(clinic_id, session_id, id)` for them. *Recommended: yes.*
10. **Demo seeder and storage.** Demo-only seeder (local and testing): on each demo clinic's in-progress session one performed procedure and one planned; on the signed session one signed procedure; synthetic notes "(fictional)"; migration in `database/migrations/treatment/`; PostgreSQL waiver recorded at close as before. *Recommended: yes.*

**Sheet tests (Step 6), to be written:** valid create and update succeeds and is audited; linking another clinic's record is rejected (session, plan item, service, currency, other patient's item); an invalid state change is rejected; rounding follows the currency; another clinic cannot read or change rows. I add: notes and fees never in the audit log, only the session's dentist performs or signs, the session rules of decision 3, and the plan item rules of decision 4.

## Step 2 approval recorded on 20 December 2026

The owner replied **"Approve as recommended"**. All ten recommendations are approved as written: (1) 11 sheet columns plus created_by, updated_at, signed_at, signed_by and the append-only session_procedure_events; (2) follow the sheet over v5, performed_at required and set by the server at creation and again at perform; (3) session link rules, including the small additive change to the closed 078 service and tests; (4) plan item rules, including the small additive change to the closed 077 service and tests; (5) pricing snapshot, currency rounding by refusal and one currency per session; (6) void with a reason, no deletion; (7) six permissions, perform and sign only by the session's own dentist, dentist role view only; (8) Procedures section inside the session panel, no new page, notes and fees never audited; (9) teeth, invoice, commission, material and tooth-event links left to later tables; (10) demo-only seeder, treatment migration folder, PostgreSQL waiver at close. Step 3 has not started and waits for "Start Step 3".

## Step 3 evidence | 20 December 2026

Built (additive; shared files touched: the demo seeder list and two tests of closed tables, see below):
- [Migration](../../database/migrations/treatment/2026_12_20_130000_create_session_procedures_table.php) (SQLite only; refuses other databases; `down()` refuses with rows):
  - **`session_procedures`:** the 11 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by`; no `deleted_at`. Composite tenant keys to the session, plan item and clinic service (`UNIQUE (clinic_id, id)` and `(clinic_id, session_id, id)` for the later tables); currency key to `currencies.code`; the seven sheet indexes; money as NUMERIC(19,4) (not negative, at most 99999999999.9999); UTC text times; notes 1 to 8000 characters without control characters; status CHECK planned, performed, signed, entered_in_error; a signature exists on a signed row (and may stay on a voided one).
  - **Triggers:** starts planned; added only to a planned or in-progress session; the fee has at most the currency's decimals; one currency per session (voided ones excluded); a plan item must be an accepted item of the session's own plan and patient with the same service and currency (checked on insert and on any change of item, service or currency); identity fixed; service, fee, currency and item change only while planned; the performed time is set once, at perform; notes change until signing; the signature is set once, at sign; allowed moves only (planned to performed or voided, performed to signed or voided, signed to voided); perform only in an in-progress session; sign only in an in-progress or completed one; a voided row is final; a signed row changes only by a void; everything is frozen once the session is signed or cancelled; no delete.
  - **Triggers on `treatment_sessions` (new, additive):** a session cannot be completed with a planned procedure, signed with a planned or performed one, or cancelled with a live one.
  - **`session_procedure_events`:** append-only history (from, to, actor, time) with a chain trigger; a void must carry a reason of 1 to 500 characters and no other move may; no update, no delete.
- [SessionProcedureStatus](../../app/Enums/SessionProcedureStatus.php) enum (`values()`, `moves()`, `canBecome()`, `isFinal()`, `isLive()`); [SessionProcedure](../../app/Models/TreatmentPlans/SessionProcedure.php) (fillable only plan item, service, fee, currency and notes; notes hidden; relations) and [SessionProcedureEvent](../../app/Models/TreatmentPlans/SessionProcedureEvent.php) (reason hidden); [SessionProcedureFactory](../../database/factories/TreatmentPlans/SessionProcedureFactory.php) (planned plus first event; `moved()` follows the allowed path with fixed times, signature and void reason).
- [DemoSessionProcedureSeeder](../../database/seeders/TreatmentPlans/DemoSessionProcedureSeeder.php), added to `DemoDataSeeder` after the session seeder (Pint also re-ordered an import there): demo-only (local and testing); on each demo clinic's in-progress session one planned, one performed and one signed procedure (AFN; services DEMO-SVC-3, -2, -1); the planned and performed ones link to the accepted plan item with the same service when the plan is in progress; notes "Demo procedure note ... (fictional)."; idempotent by session and note; signed console audits with no notes and no fee; rolls back if audit storage fails. The signed demo session gets none (a signed session is frozen).
- **Two tests of closed tables adjusted** (the real table now exists): `ClinicRoomAccessTest::test_archiving_checks_later_tables_and_fails_closed_on_unknown_shapes` (062) also drops the two new tables first; `TreatmentSessionAccessTest::test_closed_patients_audit_failures_and_recorded_procedures` (078) drops the real tables and the three session triggers before using its fictional `session_procedures` table. Step 4 replaces that guard with the real rules.

Evidence:
- [SessionProcedureSchemaTest](../../tests/Feature/SessionProcedureSchemaTest.php): 8 tests pass: replay with the exact columns, indexes, triggers and populated-rollback refusal, factory; about 40 invalid values and foreign links (other clinic's session, service, item, currency, patient); the session state rules (add, perform, sign, complete, sign and cancel guards, signed and cancelled freezing); plan item rules (proposed, other plan, other patient, other service, no plan, change while planned, fixed after perform, done item); decimals by currency (JPY 0, AFN 2, KWD 3) and one currency per session; state moves and field locks including the void of signed and performed ones; history events (chain, reason, append-only); factory states and enum.
- [SessionProcedureDemoSeederTest](../../tests/Feature/SessionProcedureDemoSeederTest.php): 4 tests pass: nothing without sessions; idempotent six procedures with the right history and audits and no notes or fees in any audit; plan item links only when an accepted plan item matches; rollback on audit failure and presence in the demo list.
- **Full PHP suite:** 1514 tests, 1414 passed, 28683 assertions, **96 old-path errors as before and 4 `AdministratorBaselineTest` failures** (43 role permissions found, 42 expected) from another process's earlier edit of `AdministratorBaseline.php` and `Permission.php`; none involve 076 to 079. PHPStan 0 errors and Pint clean on my files.
- **Development database copy** (the real file untouched; copy deleted): migrated, permissions synced on the copy only, full demo seed clean: 6 procedures (2 planned, 2 performed, 2 signed), 12 events, foreign-key check empty. Without the permission sync the seed's role step stops with "Permission clinic.treatment_sessions.view matches nothing. Run php artisan permissions:sync --apply first" (the known pending dev action).
- **Observations to report:** (1) I ran Pint on the whole `database/` folder by mistake and it re-formatted these files of other work (style only; all still parse): `migrations/access/2026_11_22_095632_...`, `migrations/clinics/2026_11_29_100200_...`, `migrations/reference-data/2026_12_06_000000_create_genders_table.php`, `migrations/users/2026_12_03_010000_...` and `2026_12_16_060000_...`, `seeders/AdministratorBootstrap.php`, `Content/DemoClinicContentSeeder.php`, `Content/PlatformContentSeeder.php`, `LocalAdminSeeder.php`, `Patients/DemoPatientSeeder.php`, `Reference/CountrySeeder.php`, `Reference/CurrencySeeder.php`, `Services/ServiceCatalogSeeder.php`, `Staff/StaffSeeder.php`, `Subscriptions/SubscriptionSeeder.php`, `SyntheticPatientBranchAccessSeeder.php`, `SyntheticPatientSeeder.php`, and `DemoDataSeeder.php`. I cannot restore the old text (git is unusable here); the owner may want to review that diff. (2) The copy of `database/database.sqlite` needed only the 078 and 079 migrations, so the real development database has been migrated up to 077 since my 078 Step 3 note; not by me.
- Not done yet: permissions, policy, validation, service, audit, HTTP and listing (Step 4); the screen (Step 5). Table 80 was not opened.

## Step 3 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 3"**: checkpoints 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above, including the two adjusted closed-table tests (062 room test, 078 session test). The Pint run over the whole database folder that reformatted other work's files is on record for the owner's review. Step 4 has not started and waits for "Start Step 4".

## Step 4 evidence | 20 December 2026

Built (validation, permissions, policy, service, audit, HTTP and listing, and the approved small changes to the closed 077 and 078 services; the screen is Step 5):
- **Permissions** (High, default deny, branch-scoped): `clinic.session_procedures.view`, `.create`, `.update`, `.perform`, `.sign`, `.void`, in [Permission.php](../../app/Models/Permissions/Permission.php) and [config/permissions.php](../../config/permissions.php). The dentist role's entry in `config/role-permission-matrix.php` gets **view only**; no role sync was run. `bootstrap/app.php` adds the access-denied page for `clinic.session_procedures.*`.
- [SessionProcedurePolicy](../../app/Policies/SessionProcedurePolicy.php): every action needs patient view, session view, procedure view and its own permission at the branch. Perform and sign are also only for the session's own dentist (checked by the service). Linking a plan item also needs plan item view.
- [Request](../../app/Http/Requests/TreatmentPlans/SessionProcedureRequest.php): create takes service, fee (digits with up to four decimals), currency and optionally plan item and notes (up to 8000, no control characters; blank means none); edit takes any of those; perform and sign take nothing; void takes a required written reason (up to 500); any other field or query string is refused.
- [SessionProcedureService](../../app/Services/TreatmentPlans/SessionProcedureService.php): one transaction per action with the session and patient rows locked.
  - **Create:** only in a planned or in-progress session; active service; active currency; fee within the currency's decimals; one currency per session (voided ones excluded); a plan item must be an accepted item of the session's own plan and patient with the same service and currency. The server sets the performed time and the creator.
  - **Edit:** planned: item, service, fee, currency, notes; performed: notes only; signed or voided: refused; nothing changed is refused.
  - **Perform** (session's dentist; session in progress) sets the performed time; **Sign** (session's dentist; session in progress or completed) sets signer and time; **Void** (its own permission, a reason, session not signed or cancelled) keeps the row and stores the reason on the history event.
  - A deceased or merged patient: everything refused except voiding a planned procedure. SQL errors are replaced by a generic error; nothing is deleted.
- **Audit:** `session_procedure.created|updated|performed|signed|voided`, ids, status and field names only; **never the notes, the fee or the void reason**; an audit failure rolls back the write and its history event.
- [Routes](../../routes/treatment-sessions.php) and [controller](../../app/Http/Controllers/Clinic/TreatmentPlans/SessionProcedureController.php) under `clinics/{clinic}/branches/{branch}/treatment-sessions/{session}/procedures`: list, options, detail, create, edit (PUT), perform, sign, void (PATCH); no delete route; every response private and no-store. The list searches by service code or name, filters status, service and currency, sorts by performed time, fee, status or service, pages by 10, 25, 50 or 100, and **never contains notes**. Options give active services with their current prices, currencies, the session's currency and the accepted items of its plan. The detail shows notes, history (with void reasons) and exactly what the user may do.
- **Approved changes to the closed services:**
  - [TreatmentSessionService](../../app/Services/TreatmentPlans/TreatmentSessionService.php) (078): completing needs no planned procedure, signing needs none planned or performed ("Perform or void…", "Sign or void…"); cancelling is refused while a performed or signed procedure exists and otherwise **voids its planned ones in the same transaction** (the plan-cancel hook does the same); the old fail-closed guard for an unknown table is gone; the session detail reports `procedure_counts` and its cancel ability follows the rule.
  - [TreatmentPlanItemService](../../app/Services/TreatmentPlans/TreatmentPlanItemService.php) and its controller (077): an item with a live (not voided) procedure cannot be cancelled and its cancel ability is off.
  - One existing 078 test lost its fictional-table section (renamed `test_closed_patients_and_audit_failures`); the cancel and procedure rules are now covered by the new tests.

Evidence:
- [SessionProcedureAccessTest](../../tests/Feature/SessionProcedureAccessTest.php): 7 tests pass: the full lifecycle (create, edit, perform, complete and sign guards, void with reasons, signed session freezes everything) with history and audit and no notes, fees or reasons in any audit; about 35 invalid creates and links (service, fee, currency, decimals, notes, plan item rules, unexpected fields, query strings) and the one-currency rule; listing, search, filters, sort, paging and options without notes; other clinic or branch denied, each permission opening only its own action, plan item view needed to link; only the session's dentist performs and signs while a manager voids; session cancel, plan item cancel and plan cancel rules; closed patients, audit-failure rollback and private headers.
- 077 and 078 access tests still pass (the 078 one with its changes); `TreatmentSessionAccessTest` 9 tests.
- **Full PHP suite:** 1521 tests, 1421 passed, 29024 assertions, **96 old-path errors as before and the 4 `AdministratorBaselineTest` failures** (43 role permissions, 42 expected) from another process's earlier edit; none involve 076 to 079. PHPStan 0 errors and Pint clean on my own files only this time (Pint run on named files).
- Decisions to note: (1) editing the notes of a performed procedure is open to every holder of the update permission (only perform and sign are dentist-only), as for session notes; (2) a session cancelled by its plan or by hand voids its planned procedures with the fixed reason "The treatment session was cancelled." (translated by the screen language at that moment); (3) voiding a performed or signed procedure needs the session to be open (not signed or cancelled), so the correction after signing is a later addendum, as approved.
- Not done: the screen (Procedures section inside the session panel), Dari and Pashto text and the frontend tests (Step 5). The development database was not touched. Table 80 was not opened.
- Shared files touched: `Permission.php`, `config/permissions.php`, `config/role-permission-matrix.php` (dentist view entry), `bootstrap/app.php`, and the closed 077 and 078 services, controllers and one 078 test (approved decisions 3 and 4).

## Step 4 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 4"**: checkpoints 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing and 12 Search are accepted on the evidence above, including the approved changes to the closed 077 and 078 services and the literal reading that every holder of the update permission may edit the notes of a performed procedure. Sorting, filtering and paging are built and tested but stay unticked until Step 6. Step 5 (the Procedures section in the session panel) has not started and waits for "Start Step 5".

## Step 5 evidence | 20 December 2026

Built (checkpoints 16 Screens and 20 Translations and states; no new page and no new sidebar link):
- [procedures-section.tsx](../../resources/js/components/treatment-sessions/procedures-section.tsx): a **Procedures** section inside the session detail panel of [the sessions page](../../resources/js/pages/clinic/treatment-sessions/index.tsx), shown only when the session detail carries `procedure_counts`.
  - List (service, fee with currency, status badge), empty state "No procedures yet.", loading state, error line.
  - One named button per action: **Add procedure**, **Save**, **Perform** (confirmation), **Sign procedure** (confirmation), **Void** then **Confirm void** with a required written reason (max 500), **Edit procedure**. Buttons appear only when the server's abilities allow them, and are disabled while a request runs.
  - Add form: optional plan item (choosing one fills service, currency and fee), service, currency (locked to the session's currency once one is used), fee, a **Use this price** button from the current price list, and notes (max 8000). Edit sends only changed fields; a performed procedure freezes service, fee, currency and plan item in the form.
  - Detail shows notes and history with void reasons; the list never has notes. The whole section is hidden if the server refuses the list (no view permission); other refusals show "You do not have access to this procedure action."; 422 messages show inline.
  - Right to left follows the existing dialog direction; values use `bdi`.
- Dari and Pashto: 32 missing keys added to each of `lang/fa-AF.json` and `lang/ps-AF.json` (the new screen text and the new 077/078/079 server messages), **machine-drafted and needing native review**. Older server messages of tables 077/078 that were already missing from both files were not added (out of scope; listed under open items).

Evidence:
- [treatment-sessions.test.tsx](../../tests/frontend/treatment-sessions.test.tsx): 15 tests pass (9 old, 6 new): list without notes and allowed buttons only; hidden without permission and empty state; add from plan item with current price and exact posted body; edit sends only changed fields and shows server validation error; perform/sign confirmation (declined confirm sends nothing); void needs the reason (required, 500) and sends it; loading and disabled state.
- Full Vitest: 78 files, 362 tests pass. `tsc --noEmit` clean. `npm run build` ok.
- PHP: 8 tests in `SessionProcedureAccessTest` (new: a browser visit without permission gets the forbidden page). Full suite: 1522 tests, 1417 passed, 29013 assertions; the 96 old-path errors and the 4 `AdministratorBaselineTest` failures as before, plus 6 concurrency tests that failed only under load while the app was quitting (`PatientBranchAccessServiceConcurrencyTest`, `PatientNumberConcurrencyTest`, `RolePermissionConcurrencyTest`); all 6 pass when run alone.
- Not verified in a real browser (dev database not migrated to 078/079); Pint and PHPStan on my files only.
## Step 5 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 5"**: checkpoints 16 React UI and 20 Localization are accepted on the evidence above. The Dari and Pashto strings still need native review and the screen has not been seen in a real browser (both stay open items). Step 6 (full runs, sheet-test mapping, N/A for 19 Delete / restore and 21 Exports, ticks for 13 to 15, 17, 18, 22, 23) has not started and waits for "Start Step 6".

## Step 6 evidence | 20 December 2026

**Sheet tests mapped to passing tests** (all in `tests/Feature`):
| Sheet test | Passing test |
|---|---|
| Valid create and update succeeds and is audited | `SessionProcedureAccessTest::test_full_lifecycle_is_audited_with_history_and_without_notes_fees_or_reasons` |
| Linking another clinic's record is rejected (session, plan item, service, currency, other patient's item) | `SessionProcedureSchemaTest` (database: foreign links, plan-item rule, currency) and `SessionProcedureAccessTest::test_rejects_bad_input_unusable_links_and_unexpected_fields` (service; other clinic's service and item, other patient's item, proposed item, session without plan) |
| An invalid state change is rejected | `SessionProcedureSchemaTest` (status path, frozen fields, final state) and the lifecycle and dentist-only tests |
| Rounding follows the currency | schema test (decimals by currency trigger) and the bad-input test (`10.555`, JPY `10.5`, one currency per session) |
| Another clinic cannot read or change rows | `test_other_clinics_branches_and_permissions_are_refused` and `test_a_browser_visit_without_permission_gets_the_forbidden_page` |
| Notes, fees and void reasons never in audit; only the session's dentist performs or signs; session rules; plan item rules | lifecycle test, `test_only_the_sessions_dentist_performs_and_signs_and_a_manager_may_void`, `test_session_and_plan_item_rules_follow_the_procedures` |
| Listing, search, filters, sort, paging | `test_listing_search_filters_sort_paging_and_options_without_notes` |
| Append-only history; seeder | schema tests and `SessionProcedureDemoSeederTest` (4 tests) |
| Closed patients, audit rollback, private headers | `test_closed_patients_audit_failures_and_private_headers` |
| Screen | `tests/frontend/treatment-sessions.test.tsx` (6 procedure tests) |

**Runs (this step, no code changed since Step 5):**
- 079 tests: schema 8 (181 assertions), seeder 4 (31), access 8 (307), 078 access 9 (345); Vitest page file 15; all pass.
- Last full PHP suite (after the Step 5 code): 1522 tests, 1417 passed, 29013 assertions; 96 old-path errors as before; 4 `AdministratorBaselineTest` failures from another process's edit; 6 concurrency tests failed only while the app was shutting down and pass alone. None involve 079.
- Full Vitest 78 files, 362 tests pass; `tsc` clean; build ok; Pint and PHPStan clean on my files.

**Checkpoint proposals, by evidence:**
- **13 Sorting, 14 Filtering, 15 Pagination:** list sort (performed time, fee, status, service; asc or desc), filters (status, service, currency, search by service code or name) and paging (10, 25, 50, 100) built and tested in the listing test. The screen lists up to 100 procedures of one session, with no controls of its own.
- **17 Create, 18 Update:** create and update (planned: item, service, fee, currency, notes; performed: notes only) built, audited and tested in service, HTTP and screen, including perform, sign and void.
- **19 Delete / restore: N/A (needs your "Confirm N/A").** Reason: approved decision 6: procedures are never deleted; the database refuses deletes and there is no delete route, button or permission. A wrong procedure is voided (entered in error) with a written reason and stays in the record.
- **21 Exports: N/A (needs your "Confirm N/A").** Reason: the sheet lists no export and Step 2 approved none; clinical notes and fees must not leave the screen in bulk. An invoice or report belongs to its own table or reporting module.
- **22 Automated tests:** the list above.
- **23 Acceptance tests:** the sheet tests above all pass.
- **24 Close:** Step 7.

Not verified: the screen in a real browser; Dari and Pashto wording; PostgreSQL (waiver at close).

## Step 6 acceptance recorded on 20 December 2026

The owner replied **"Confirm N/A and accept"**: 19 Delete / restore and 21 Exports are N/A for the reasons written above, and 13, 14, 15, 17, 18, 22 and 23 are accepted on the evidence above. Open and carried to close: PostgreSQL waiver, native review of Dari and Pashto, no real-browser check, and failures in other processes' areas (AdministratorBaseline). Step 7 (close, 24) has not started and waits for "Approve and close".

## Close recorded on 20 December 2026

The owner replied **"Approve and close"**. Table 079 `session_procedures` is closed: checkpoints 01 to 24 are done (19 and 21 N/A). **PostgreSQL waiver:** the migrations and triggers are SQLite only and refuse other databases; a PostgreSQL port was not built or run, recorded as the owner's decision (as for 064 to 078). **Carried forward, not closed by this table:** the real development database still lacks migrations 062 to 079, the permission sync, the role sync and the demo seeders (backup and the owner's word first); native review of Dari and Pashto text (and older 077/078 server messages missing from both language files); no real-browser check of the 075 to 079 screens; the 96 old-path test errors; the `AdministratorBaselineTest` failures caused by another process's edits; tables 060 and 062 stay open on PostgreSQL. Table 80 `procedure_teeth` is not opened and waits for "Open 80".

## Questions for the owner (step 2)
1. Approve the 11 sheet columns and the 4 additive ones and the extra append-only history table? (1)
2. Follow the sheet over v5, with the server-set `performed_at`? (2)
3. Approve the session link rules and the small additive change to the closed 078 service and tests? (3)
4. Approve the plan item rules and the small additive change to the closed 077 service and tests? (4)
5. Approve the pricing, rounding and one-currency-per-session rules? (5)
6. Approve voiding with a reason and no deletion? (6)
7. Approve the six permissions and the dentist-only actions? (7)
8. Approve the Procedures section inside the session panel instead of a new page, and the audit rules? (8)
9. Approve leaving teeth, invoice, commission, material and tooth-event links to their own tables? (9)
10. Approve the demo-only seeder, the folder and the PostgreSQL waiver at close? (10)

Reply "Approve as recommended" or give changes. Nothing is built until you approve.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

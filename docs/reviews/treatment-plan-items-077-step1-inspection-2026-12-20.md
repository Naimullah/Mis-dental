# 077 treatment_plan_items | Step 1 inspection | 20 December 2026

Sheet: R1.6, S05 Treatment plans, sessions & procedures, size L (4 days, working days 118-121), **protected** lifecycle (no routine soft delete of signed or evidentiary rows; correction through approved actions; draft deletion only if explicitly approved). Needs: clinic_services, clinics, currencies, diagnoses, treatment_plans. Used later by: session_procedures, laboratory_cases, treatment_plan_item_teeth. Next table after this one: 78 treatment_sessions.

Status: Closed on 20 December 2026. 01 to 24 done (19 and 21 N/A).

## Findings

**New app.** No migration, model, route, service, page, factory, seeder, permission or translation for `treatment_plan_items` (searched app, database, routes, resources, config, tests and lang; the only hit is the 075 note naming it as a later user of diagnoses). Everything is new.

**Legacy app (`D:\dental\dentalMIS`).** No `treatment_plan_items` table, migration or model. Only the old permission `clinical.treatment_plans.manage` exists, which says nothing about this table. The v5 documentation lists the table with the sheet's 9 fields, with these differences:

| Field | v5 documentation | Your sheet |
|---|---|---|
| `diagnosis_id` | NULL allowed | **required** |
| `estimated_fee` | NUMERIC(18,4) | NUMERIC(19,4) |
| `priority` | SMALLINT NULL | **required** |
| `status` | VARCHAR(24) | VARCHAR(40) |

I follow the sheet (the newer instruction). The documentation suggests only "scoped clinical workflow; create, read and correct with explicit grants, audit and retention safeguards; no unrestricted CRUD", which matches this plan.

**Dependencies (are they signed off?):**
- `clinics`: closed earlier.
- `currencies`: closed in the reference-data block (SQLite acceptance of 7 December). Primary key `code`; `minor_units` (decimal places) and `is_active`.
- `diagnoses` (075): **closed 17 December.** It has `UNIQUE (clinic_id, patient_id, id)`, so a composite key can prove a diagnosis belongs to the same patient. States provisional, confirmed, resolved, entered_in_error. Diagnosis text and code are clinical text and are restricted.
- `treatment_plans` (076): **closed today.** `UNIQUE (clinic_id, id)`, `(clinic_id, patient_id, id)` and `(clinic_id, branch_id, id)`; states draft, proposed, accepted, in_progress, completed, rejected, cancelled, superseded; new versions through `supersedes_plan_id`; content frozen after draft.
- `clinic_services`: accepted earlier in the services block, but **no final sign-off record was found** (said the same in the 065 note). It has `UNIQUE (clinic_id, id)`, `is_active` and no branch column. The dev database has 0 rows and no seeder creates any, so a demo seeder for this table must also create demo clinic services (demo-only, local and testing).
- `clinic_service_prices` (table 47): per service and currency, dated; the existing price rule refuses a price with more decimals than the currency allows. I reuse that rule for the fee.

**Gaps the sheet leaves open (these need your decisions):**
1. Nothing proves the diagnosis belongs to the same patient as the plan, because the item has no patient column. A composite key needs one.
2. Items need a branch for branch-scoped access, like plans.
3. How item states connect to the plan's states is not stated (who may add, edit, accept, finish or cancel an item, and when).
4. "Rounding follows the currency" has no rule: round, or refuse extra decimals?
5. `priority` has no range; no creator or history columns; no deletion rule.
6. `diagnosis_id` is sensitive (restricted, never logged).
7. New versions of a plan (076) have items that must carry over.

## Proposal

### Columns (the 9 sheet columns plus additive ones; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, FK clinics.id; fixed |
| `branch_id` (**added**) | BIGINT | required; fixed; same branch as the plan |
| `patient_id` (**added**) | BIGINT | required; fixed; same patient as the plan and the diagnosis |
| `plan_id` | BIGINT | required; composite FK (clinic_id, branch_id, patient_id via plan) to treatment_plans; fixed |
| `diagnosis_id` | BIGINT | required; composite FK (clinic_id, patient_id, diagnosis_id) to diagnoses; fixed; **sensitive** |
| `clinic_service_id` | BIGINT | required; composite FK (clinic_id, clinic_service_id) to clinic_services; changes only while the plan is draft |
| `estimated_fee` | NUMERIC(19,4) | required; 0 up to 99,999,999,999.9999; no more decimals than the currency allows (service and trigger) |
| `currency_code` | CHAR(3) | required; FK currencies.code; must be active |
| `priority` | SMALLINT | required; whole number 1 to 99 (1 first) |
| `status` | VARCHAR(40) | required; proposed, accepted, done, cancelled; CHECK and PHP enum |
| `created_by` (**added**) | BIGINT | required, FK users.id; fixed |
| `created_at`, `updated_at` (**added**) | TIMESTAMPTZ | required; UTC text in SQLite, as in 075 and 076 |

Keys and indexes: primary key `id`; `UNIQUE (clinic_id, id)`, `(clinic_id, plan_id, id)` and `(clinic_id, patient_id, id)` so that session procedures, lab cases and item teeth can tie to the item later; composite tenant keys on plan (clinic, branch, patient), diagnosis (clinic, patient) and service (clinic); indexes on clinic, plan, diagnosis, clinic service, currency, creator and (plan, priority). No `deleted_at`. No uniqueness on service plus diagnosis, because the same service may be repeated for different teeth (teeth come with `treatment_plan_item_teeth` later).

### States and moves

- proposed (start) → accepted | cancelled
- accepted → done | cancelled
- done, cancelled: final.
- New rows are inserted only as proposed. Nothing is deleted; an unwanted item is cancelled and stays in the record.
- Database triggers enforce moves and frozen content; an append-only `treatment_plan_item_events` history (clinic, item, from, to, actor, time) as in 075 and 076.
- Fee, currency, priority, service change only while the item is proposed **and** its plan is draft; plan, diagnosis, patient, branch and creator never change.

### Service, plan link and access rules

- **Plan link (changes the closed 076 service, additively):**
  - Items are added or edited only while the plan is draft.
  - A plan can be proposed only with at least one item that is not cancelled.
  - Accepting a plan accepts all its proposed items in the same transaction (the patient accepts the plan as a whole; there is no separate "accept item" button).
  - An item is marked **done** only while its plan is in progress, by the plan's primary dentist.
  - A plan can be completed only when no item is still proposed or accepted.
  - Cancelling or rejecting a plan cancels its open items in the same transaction. A superseded plan keeps its items as they were.
  - A new version copies the old plan's items that are proposed or accepted (as proposed, same diagnosis, service, fee, currency and priority) into the new draft; done and cancelled items stay with the old plan.
- **Diagnosis rule:** at creation the diagnosis must belong to the same patient and be provisional or confirmed (not resolved or entered in error). Later diagnosis changes do not change the item. Showing the diagnosis needs diagnoses view at the branch; without it the item shows no diagnosis.
- **Service and money:** the clinic service must be active in the same clinic. The fee is typed; the screen shows the current clinic price for that currency as a suggestion only. All items of one plan use one currency (the first item sets it). A fee with more decimals than the currency's `minor_units` is **refused** (same rule as service prices), not silently rounded.
- **Permissions** (default deny, branch-scoped, High): `clinic.treatment_plan_items.view`, `.create`, `.update`, `.progress` (done), `.cancel`; each also needs treatment plan view and patient view at the branch. The primary dentist makes create, update and done; cancel needs the `cancel` permission.
- Patient visible and not closed; one transaction per action with the patient row locked; signed audit `treatment_plan_item.created|updated|completed|cancelled` (accepting through the plan is audited as `treatment_plan_item.accepted`). The audit records ids, status and field names only: **never the diagnosis id, and no fee value**.
- **Screen:** items appear inside the plan detail panel of the treatment plans page (list with service, fee, currency, priority, status, plus "Add item", "Edit item", "Mark done", "Cancel item" buttons shown only when allowed), not as a separate sidebar page. English, Dari, Pashto, right-to-left test, validation, empty, loading and access-denied states.
- Demo-only seeder (local and testing): demo clinic services and prices where missing, then items on the demo plans; needs `DEMO_DIAGNOSIS_CODES_REVIEWED=true` diagnoses to link, so it skips items when no diagnosis exists.
- PostgreSQL is not built (the waiver is asked at close, as before).

## Questions for you

1. **Extra columns.** Add `branch_id`, `patient_id`, `created_by`, `created_at`, `updated_at` and the append-only `treatment_plan_item_events` history, so the database proves same patient, same branch and a history exists? *Recommended: yes.*
2. **Follow the sheet over v5.** Keep `diagnosis_id` and `priority` required, NUMERIC(19,4) and status VARCHAR(40)? *Recommended: yes.*
3. **Plan link.** Approve the rules above (items only while the plan is draft; propose needs one item; accepting a plan accepts its items; done only while in progress; complete needs no open items; cancel or reject cancels open items; a new version copies open items)? This adds small changes to the closed 076 service and tests. *Recommended: yes.*
4. **Money.** Refuse a fee with more decimals than the currency allows (like prices), allow 0, one currency per plan, fee only suggested from the price list? *Recommended: yes.*
5. **Diagnosis.** Link only provisional or confirmed diagnoses of the same patient, show the diagnosis only to users who may view diagnoses, never log it? *Recommended: yes.*
6. **Priority.** Whole number 1 to 99, no uniqueness? *Recommended: yes.*
7. **Who acts and deletion.** Primary dentist for create, update and done; `cancel` permission holders for cancelling; **no deletion at all**, not even a proposed item? *Recommended: yes.*
8. **Screen.** Items inside the existing plan detail panel, no new sidebar entry? *Recommended: yes.*
9. **Demo seeder.** Create demo clinic services and prices (local and testing only) so items can be demonstrated? *Recommended: yes.*

If you answer "Approve as recommended", Step 2 is recorded and Step 3 (migration, enum, models, factory, demo seeder, schema tests) starts only on your next go-ahead.

## Step 2 approval recorded on 20 December 2026

The owner replied **"Approve as recommended"**. All nine recommendations are approved: (1) extra columns `branch_id`, `patient_id`, `created_by`, `created_at`, `updated_at` and the append-only `treatment_plan_item_events`; (2) follow the sheet over v5 (diagnosis and priority required, NUMERIC(19,4), status VARCHAR(40)); (3) the plan-link rules, including small additive changes to the closed 076 service and tests; (4) fees with too many decimals refused, 0 allowed, one currency per plan, price list only a suggestion; (5) only provisional or confirmed diagnoses of the same patient, shown only to users who may view diagnoses, never logged; (6) priority 1 to 99, no uniqueness; (7) primary dentist for create, update and done, `cancel` holders cancel, no deletion at all; (8) items inside the plan detail panel, no sidebar entry; (9) demo-only clinic services and prices for the seeder. Checkpoints 01 and 02 are ticked. Step 3 has not started and waits for "Start Step 3".

## Step 3 evidence | 20 December 2026

Built (additive; shared files touched are listed at the end):
- [Migration](../../database/migrations/treatment/2026_12_20_110000_create_treatment_plan_items_table.php) in the `treatment` folder, refusing PostgreSQL; `down()` refuses when either table has rows. It creates two tables:
  - **`treatment_plan_items`**: the 9 sheet columns plus the approved `branch_id`, `patient_id`, `created_by` and both times. `estimated_fee` NUMERIC(19,4) from 0 to 99,999,999,999.9999 (numbers only); `priority` a whole number 1 to 99; status proposed, accepted, done or cancelled; times in the UTC format. No `deleted_at`. Composite tenant keys: the plan with its branch and with its patient (so the item sits at the plan's branch and patient), the diagnosis with the patient, the clinic service with the clinic; currency key to `currencies.code`. Unique `(clinic, id)`, `(clinic, plan, id)` and `(clinic, patient, id)` for later tables. Indexes on clinic, plan with priority, diagnosis, service, currency and creator.
  - **Triggers:** an item starts only as proposed and only in a draft plan; identity (clinic, branch, patient, plan, diagnosis, creator, creation time) never changes; service, fee, currency and priority change only while the item is proposed and the plan is a draft; status moves only proposed to accepted or cancelled and accepted to done or cancelled; done and cancelled are retained unchanged; the fee may not have more decimals than the currency's `minor_units`; open items of one plan use one currency (a cancelled item no longer counts); no delete.
  - **`treatment_plan_item_events`** (approved history table): clinic, item, from status, to status, actor, time. The first event has no from status and goes to proposed; each later event must start where the previous ended and follow an allowed move; tied to the same clinic's item; no update, no delete. It holds no clinical text and no fee.
  - Rules that need the clock, the acting user or other clinical tables (diagnosis provisional or confirmed, service and currency active, plan state moves, who acts, the plan-link rules of decision 3) are left to the Step 4 service.
- [TreatmentPlanItemStatus](../../app/Enums/TreatmentPlanItemStatus.php) enum with the allowed moves, `isFinal` and `isOpen`; [TreatmentPlanItem](../../app/Models/TreatmentPlans/TreatmentPlanItem.php) (diagnosis hidden from serialization; fee kept as a four-decimal string; no soft delete) and [TreatmentPlanItemEvent](../../app/Models/TreatmentPlans/TreatmentPlanItemEvent.php) models; [factory](../../database/factories/TreatmentPlans/TreatmentPlanItemFactory.php) with a first history event and a `moved` state that records each event.
- [DemoTreatmentPlanItemSeeder](../../database/seeders/TreatmentPlans/DemoTreatmentPlanItemSeeder.php): demo-only; makes three fictional clinic services with an AFN price per demo clinic when missing, then two plans per clinic: TP-DEMO-I1 (draft, two proposed items) and TP-DEMO-I2 (proposed, accepted, started; one item done, one cancelled). Items link an open demo diagnosis of PT-000001; a clinic without one is skipped, and TP-DEMO-I2 needs a given treatment-type consent. Idempotent; each step writes its history event and a signed console audit with no fee, no diagnosis and no notes; rolls back if audit fails; listed in `DemoDataSeeder` after the plan seeder.

Evidence:
- [TreatmentPlanItemSchemaTest](../../tests/Feature/TreatmentPlanItemSchemaTest.php): 6 tests, 170 assertions pass. They cover: replay with exact columns, indexes, factory, populated-rollback refusal; about 40 invalid inserts rejected (bad fee, priority, status, currency, another clinic's, another patient's or missing plan, diagnosis and service, wrong patient or branch, bad times) and inserts into plans that are no longer draft; fees against currencies with 0, 2 and 3 decimals and the one-currency rule (also on edit, and after cancelling); every allowed and refused status move, frozen identity and content, frozen content once the plan leaves draft, no deletes; the history chain, other-clinic and bad events, append-only; factory states and enum rules.
- [TreatmentPlanItemDemoSeederTest](../../tests/Feature/TreatmentPlanItemDemoSeederTest.php): 3 tests, 33 assertions pass (nothing made without a diagnosis; drafts only without a consent; full set after consents, idempotent, audited without fees or diagnosis text; audit failure rolls everything back; seeder is in the demo list).
- Related filter (`TreatmentPlan|Diagnosis|PatientConsent|ClinicService|Currenc`): 171 tests, the only errors are the 36 known old-path ones. Full PHP suite: 1471 tests, 1375 passed, 27462 assertions, **96 errors, all the known old-path failures**, none in 076 or 077. PHPStan and Pint pass on my files; Pint touched only my own files.
- Run on a **copy** of the development database: migrations 062 to 077 applied to the copy only (clean) and the full demo seeder run; 6 plans, 4 proposed items (the dev copy has no given consents, so only the draft plans get items), 4 item history events, demo services made, `pragma foreign_key_check` empty; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 077, permission sync and seeders are still pending there).
- Not yet built: permissions, policy, validation, service with the plan-link rules, routes, screen (Steps 4 and 5). The 076 service is not yet changed. Table 74 was not opened.
- Shared files touched: `database/seeders/DemoDataSeeder.php` (one import, one list line). No existing test needed changing.

## Step 3 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 3"**: checkpoints 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above. Step 4 (permissions, policy, validation, service with the plan-link rules and the small additive 076 service changes, audit, HTTP, listing) has not started and waits for "Start Step 4".

## Step 4 evidence | 20 December 2026

Built (validation, permissions, policy, service, audit, HTTP and listing, and the approved plan-link changes; the screen is Step 5):
- **Permissions** (High, default deny, branch-scoped): `clinic.treatment_plan_items.view`, `.create`, `.update`, `.progress` (mark done), `.cancel`, added to [Permission.php](../../app/Models/Permissions/Permission.php) and [config/permissions.php](../../config/permissions.php). No role is granted them; no permission sync was run.
- [TreatmentPlanItemPolicy](../../app/Policies/TreatmentPlanItemPolicy.php): every action needs patient view, plan view, item view and its own permission at the branch. Adding, editing and marking done also need the user to be the plan's primary dentist; cancelling needs only its permission. Linking or showing a diagnosis also needs diagnoses view.
- [Request](../../app/Http/Requests/TreatmentPlans/TreatmentPlanItemRequest.php): create takes diagnosis, clinic service, fee (text of digits with up to four decimals), currency (three capitals) and priority 1 to 99; edit takes any of service, fee, currency, priority; done and cancel take nothing; any other field or query string is refused (so a typed plan, status, patient, branch or creator is refused).
- [TreatmentPlanItemService](../../app/Services/TreatmentPlans/TreatmentPlanItemService.php): one transaction per action with the patient row locked.
  - **Add:** plan must be draft; diagnosis must be the plan patient's own, at the branch, provisional or confirmed (and the user may view diagnoses); service active in the clinic; currency active; fee with no more decimals than the currency allows; one currency per plan (open items).
  - **Edit:** proposed item in a draft plan only. **Done:** accepted item in a running plan. **Cancel:** open item while the plan is not finished; allowed for a closed patient so work can be closed out. Other actions are refused for deceased or merged patients.
  - Every status change writes its history event; SQL errors are replaced by a generic error so no fee or diagnosis leaks. Nothing is deleted.
- **Plan-link changes to the closed 076 service** (approved decision 3), in [TreatmentPlanService](../../app/Services/TreatmentPlans/TreatmentPlanService.php): proposing needs at least one item that is not cancelled; accepting needs a proposed item and accepts all proposed items in the same transaction; completing is refused while an item is proposed or accepted; cancelling or rejecting cancels the open items; a new version copies the open items (as proposed, same diagnosis, service, fee, currency and priority) and a superseded plan keeps its items. The plan detail also reports `item_counts` and its propose, accept and complete abilities follow the item rules.
- **Audit:** signed events `treatment_plan_item.created|updated|accepted|completed|cancelled` with ids, status and field names only; **never the diagnosis and no fee value**. An audit failure rolls back the write and its history event, including a plan accept that moves its items.
- [Routes](../../routes/treatment-plans.php) and [controller](../../app/Http/Controllers/Clinic/TreatmentPlans/TreatmentPlanItemController.php), under `clinics/{clinic}/branches/{branch}/treatment-plans/{plan}/items`: list, options, detail, create, edit (PUT), complete and cancel (PATCH); no delete route. The list searches service code or name; filters status, service and currency; sorts by priority, fee, status or service; pages by 10, 25, 50 or 100; and **never contains the diagnosis**. The options give the patient's open diagnoses (only with diagnoses view), active services with their current prices (a suggestion only), active currencies and the plan's currency. The detail (`no-store`) shows the diagnosis only to users who may view diagnoses, plus history and exactly what the user may do. `bootstrap/app.php` adds the access-denied page for `clinic.treatment_plan_items.*`.

Evidence:
- [TreatmentPlanItemAccessTest](../../tests/Feature/TreatmentPlanItemAccessTest.php): 7 tests, 250 assertions pass (three consecutive runs). They cover: the full lifecycle through the plan, audited with history, and no diagnosis or fee value in any audit or history table; the plan-link rules (propose without an item refused, accept moves items, complete refused with open items, cancel and reject cancel items, new version copies only open items, a superseded plan keeps its items); bad input (negative, too many decimals for the currency, wrong currency, inactive, other clinic's, resolved, voided, other patient's or missing diagnosis and service, unexpected fields, mixed currency, plan not draft); listing, search, filters, sort, paging and options without the diagnosis; other clinic and branch denial and each permission opening only its own action; only the primary dentist adding, editing and completing while a manager may cancel; closed patients and audit failures rolling back.
- [TreatmentPlanAccessTest](../../tests/Feature/TreatmentPlanAccessTest.php) (076) updated for the new plan rules (every plan it proposes now gets an item first; completing finishes items first) and gained one more check: 9 tests, 333 assertions pass.
- Full PHP suite: 1478 tests, 1382 passed, 27745 assertions, **96 errors, all the known old-path failures**, none in 076 or 077. PHPStan and Pint pass on my files; Pint touched only my own files.
- Not done: the React screen (items inside the plan detail panel), Dari and Pashto text, frontend tests (Step 5). No role was granted the new permissions and the development database was not touched. Table 74 was not opened.
- Shared files touched: `Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `routes/treatment-plans.php`, and the closed 076 service, controller and access test (approved decision 3).

## Step 4 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 4"**: checkpoints 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing and 12 Search are accepted on the evidence above, including the approved plan-link changes to the closed 076 service. Sorting, filtering and paging are built and tested in the listing but stay unticked until Step 6. Step 5 (React screen) has not started and waits for "Start Step 5".

## Step 5 evidence | 20 December 2026

Built the screen (approved decision 8: items live inside the existing plan detail panel, no new sidebar entry):
- [Page](../../resources/js/pages/clinic/treatment-plans/index.tsx): a new **Items** section in the plan detail panel.
  - List of the plan's items with priority, service, fee and currency, and a status badge (never the diagnosis). Empty, loading, validation, error and access-denied states.
  - **One named button per action**, shown only when the server says the user may: Add item (create permission, primary dentist, draft plan), Edit item, Mark done, Cancel item (asks to confirm). Opening an item shows its service, fee, priority, history and, only for users who may view diagnoses, its diagnosis.
  - The add form offers only the patient's open diagnoses, the clinic's active services and active currencies, shows the current price list for the chosen service and currency with a "Use this price" button (a suggestion only), and shows the server's validation messages (for example too many decimals for the currency).
  - The plan panel reloads after every item change, and a draft plan with no item says so before proposing.
  - Right to left, `<bdi>` for numbers and codes, UTC labels, as for plans.
- Text: 17 Dari and 17 Pashto strings added (machine-drafted, **need native review**). The status labels Proposed, Accepted and Cancelled already existed.

Evidence:
- `tests/frontend/treatment-plans.test.tsx`: 13 tests (the 7 plan tests, now answering the items requests, plus 6 new): item list without the diagnosis, empty state and the "add an item first" hint, adding an item from server choices with the price suggestion, validation message, Mark done and Cancel item with their own buttons while hiding unusable ones, access denied. Frontend suite: 77 files, 345 tests pass.
- Full PHP suite: 1478 tests, 1382 passed, 27749 assertions, **96 errors, all the known old-path failures**, none in 076 or 077 (no PHP changed; the language files are checked by the suite).
- `tsc --noEmit` and `npm run build` pass; Prettier applied to the files I changed. ESLint is not runnable here.
- **Not verified in a real browser**; only component tests and server tests ran. The development database was not touched. Table 74 was not opened.
- Shared files touched: `lang/fa-AF.json`, `lang/ps-AF.json` (additions only) and the 076 treatment plans page and its test file.

## Step 5 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 5"**: checkpoints 16 React UI and 20 Localization are accepted on the evidence above (Dari and Pashto text still needs native review; the screen is not verified in a real browser). Step 6 has not started and waits for "Start Step 6".

## Step 6 evidence | 20 December 2026

Final runs (no code changed since Step 5):
- Full PHP suite: 1478 tests, 1382 passed, **96 errors, all the known old-path failures**, none in 076 or 077. The `TreatmentPlan` filter (076 and 077): 33 tests, 1082 assertions pass (8 plan schema, 9 plan access, 6 item schema, 7 item access, 3 item seeder).
- Frontend: 77 files, 345 tests pass. `tsc --noEmit` and `npm run build` pass. PHPStan and Pint pass on every 077 file.

Sheet tests mapped to ours:
| Sheet test | Covered by |
|---|---|
| Valid create and update succeeds and is audited | Item access: full lifecycle (add, edit, accept through the plan, done, cancel), each audited with history, no diagnosis or fee value in any audit or history table |
| Linking another clinic's record is rejected | Item schema: another clinic's, another patient's or missing plan, diagnosis and service refused by the composite keys; Item access: other clinic's service and diagnosis, other patient's diagnosis refused (422), other clinic or branch gets 404/403 |
| Invalid state change is rejected | Item schema: every allowed and refused move, final items unchanged, content frozen once the plan leaves draft; Item access: invalid moves return 422, plan rules (complete with open items, add to a non-draft plan) |
| Rounding follows the currency | Item schema: fees against currencies with 0, 2 and 3 decimals refused or accepted by the trigger; Item access: too many decimals refused for AFN and JPY, one currency per plan; screen shows the message |
| Another clinic cannot read or change rows | Item access: list, detail, options, create, edit, done and cancel from another clinic or branch all refused, rows unchanged |

Checkpoints this step asks to tick:
- 13 Sorting, 14 Filtering, 15 Pagination: listing test (sort by priority, fee, status, service; filters status, service, currency, search by service code or name; per page 10/25/50/100, invalid values refused).
- 17 Create and 18 Update: add item, edit while proposed in a draft plan, done, cancel, and the plan-link moves; all audited, with permission, primary-dentist and closed-patient rules.
- 22 Automated tests and 23 Acceptance tests: the runs and mapping above.
- **19 Delete / restore: N/A, needs "Confirm N/A".** Reason: a treatment plan item is never deleted. Database triggers refuse deletion of items and history, there is no delete route or button, and an item that is no longer wanted is cancelled (or cancelled with its plan), which keeps the record. So there is nothing to restore.
- **21 Exports: N/A, needs "Confirm N/A".** Reason: the sheet asks for no export, and items hold a diagnosis link and fees tied to a patient's treatment; a list or file export would copy them out of the audited screen. No export was built.

Not done: Step 7 (close, with the PostgreSQL waiver). Dari/Pashto text needs native review; the screen is not verified in a real browser; the development database is untouched.

## Step 6 acceptance recorded on 20 December 2026

The owner replied **"Confirm N/A and accept"**: 19 Delete / restore and 21 Exports are N/A for the reasons written above; 13, 14, 15, 17, 18, 22 and 23 are accepted. Only 24 Close remains; it waits for "Approve and close" with the PostgreSQL waiver.

## Close recorded on 20 December 2026

The owner replied **"Approve and close"**. Table 077 `treatment_plan_items` is closed with all 24 checkpoints done (19 Delete / restore and 21 Exports N/A). **PostgreSQL waiver:** the owner accepts closing without a PostgreSQL build or run of this table; the SQLite migration refuses other databases, as for the earlier closed tables.

Open items carried forward: the 96 old-path test errors in older tests; the development database still needs a backup and the owner's word before migrations 062 to 077, permission sync, role sync and demo seeding; Dari and Pashto text needs native review; the 075, 076 and 077 screens are not verified in a real browser; a dentist sign-off of plan and item states is unconfirmed; `clinic_services` has no final sign-off record; tables 060 and 062 stay open on PostgreSQL. Table 074 was never opened. Table 078 `treatment_sessions` is next and opens only on "Open 78".

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization
[x] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

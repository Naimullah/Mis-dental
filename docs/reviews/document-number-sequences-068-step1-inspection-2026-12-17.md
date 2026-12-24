# 068 document_number_sequences | Step 1 inspection | 17 December 2026

Sheet: R1.5, T07 Finance masters and compensation configuration, size S, **protected** lifecycle (no routine soft deletion). Needs document_numbering_policies (067). Used by no later table. Next table after this one: 069 finding_codes.

**Status of 067:** the owner pasted this sheet instead of replying "Approve and close", so **067 is not closed**: checkpoint 24 is still open and the PostgreSQL waiver has not been confirmed. This inspection changes nothing in 067 yet; decision A below proposes one small change to 067 that needs the owner's word.

## Findings

**New app.** No migration, model, route, service, page, factory or seeder for `document_number_sequences`. The only mentions are my own: the 067 service's lock check and its stand-in test table, which expect columns `clinic_id` and `policy_id`. Related counters that already exist and stay as they are: `patient_number_sequences` and `appointment_number_sequences`, each advanced by an allocator that needs an open transaction (atomic `UPDATE ... RETURNING`, first row inserted when missing, overflow refused).

**Legacy app (`D:\dental\dentalMIS`).** No document number sequence or similar table, so there are no legacy fields to carry over.

**Signed-off dependency.** `document_numbering_policies` is built and accepted through checkpoint 23, but **not closed** (see above). Please confirm it counts as signed off for this table's purposes, or close 067 first.

**Concurrent change noticed.** Another session has moved the migration files into domain folders (`database/migrations/appointments/`, `rooms/` and so on, loaded by `AppServiceProvider`). My 067 migration now sits in `database/migrations/appointments/`. Paths in my older notes are stale; I did not touch this.

**Points where the sheet needs a decision.**
1. **No `clinic_id`.** The sheet has only `numbering_policy_id`. Every other tenant table here carries `clinic_id` with a composite key, and 067 already provides unique (`clinic_id`, `id`) for exactly this.
2. **Column name versus the 067 lock.** The sheet calls it `numbering_policy_id`; my 067 lock check looks for `policy_id`.
3. **`period_key` is free text (40).** It must be derived from the policy and the date, never typed.
4. **"Safe to run again"** is ambiguous for a counter.
5. **Seed data.** A seeded counter row would lock the demo policies' formats (067 rule) and imply numbers were issued.
6. **No screen, no routes.** Most of the 24 checkpoints (listing, search, UI, create, edit, delete, localization, exports) do not apply.

## Proposal (the 5 sheet columns plus `clinic_id`; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, restrictive key to `clinics` (added) |
| `numbering_policy_id` | BIGINT | required; composite restrictive key (`clinic_id`, `numbering_policy_id`) to `document_numbering_policies` (`clinic_id`, `id`) |
| `period_key` | VARCHAR(40) | required: `ALL` (policy never restarts) or a four-digit year `2000` to `2999` (policy restarts yearly) |
| `current_value` | BIGINT | required, the last number issued, at least 1 |
| `updated_at` | DATETIME (UTC text) | required, set on every issue |

Keys, checks, triggers (this table only):
- Unique (`numbering_policy_id`, `period_key`): one counter per policy and period. Index (`clinic_id`, `numbering_policy_id`). No `created_at`: the sheet does not list it.
- Checks: `period_key` pattern, `current_value` between 1 and the BIGINT limit, timestamp format.
- Triggers: a new row must start at 1; the period must match the policy (never means `ALL`, yearly means a year); an update may only raise `current_value` by exactly 1 and may not change clinic, policy or period (counters never go down, jump or move); **no delete**; a counter can only be created or advanced while its policy is active and not archived; the migration refuses PostgreSQL and `down()` refuses when rows exist.

## Decisions I recommend (A to K)

- **A. `clinic_id` added, and 067 lock updated:** add `clinic_id` with the composite key; keep the sheet's name `numbering_policy_id`; change the **067 service's lock check and its stand-in test** from `policy_id` to `numbering_policy_id` (a two-line change plus its test), so the real table locks policies as 067 promised. **This edits 067 before it is closed; it needs your word.**
- **B. Only a service writes:** `DocumentNumberAllocator`, like the patient and appointment allocators: `allocate(clinic, branch, document type, moment)` must run inside an open transaction (otherwise refused), picks the policy (an active branch policy, else the active clinic-wide policy; none means refused), derives the period from the moment in the branch's time zone, advances the counter with one atomic statement (`UPDATE ... RETURNING`, first row inserted when missing; the unique key settles races) and returns the printed number from the policy's format, for example `INV-2026-000007`.
- **C. Numbers are never reused or renumbered:** a rolled-back transaction gives its number back (no gaps from failures), and issued numbers live on the documents, not here. The counter only goes up by one.
- **D. Width limit:** when the counter would pass the policy's width capacity (for example 999999 at width 6) allocation is refused with a clear message instead of printing a longer number.
- **E. "Safe to run again":** read as: repeating a call inside the same transaction after a rollback never double-counts, and the demo seeder is idempotent. The allocator itself is **not** idempotent per document (each call issues a new number); a document must call it once and store the result. If you want per-document idempotency, it needs a document reference column, which is for the later invoice tables.
- **F. Audit:** one signed `document_number_sequence.created` event when a counter is created (first number of a period), with the policy id and period only; **no audit per increment** (the issuing document is the evidence and would otherwise flood the log); no free text.
- **G. No routes, no page, no API:** a test lists every route and asserts none addresses this table, the policy list props and JSON contain no counter data, and there is no model route binding. No new permission.
- **H. Seeder:** none. Counters appear on first issue; seeding them would lock the demo formats and fake issued numbers. The migration test and the allocator tests are the seed evidence. (If you want demo counters anyway, say so.)
- **I. Model:** a read-only Eloquent model (create and update only through the allocator, delete blocked) plus a factory for tests.
- **J. Not applicable, proposed (owner confirms at Step 6, with reasons):** 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update, 19 Delete / restore, 20 Localization (the allocator's error messages are translated, but there is no screen), 21 Exports. Applicable: 01 to 09, 22, 23, 24, with 06 as the allocator's input checks, 08 as the policy and branch access rules and 09 as above.
- **K. PostgreSQL:** not built; SQLite triggers, as for 064 to 067. Waiver asked at close.

## Open questions for you
1. Approve adding `clinic_id` with the composite key, and updating the 067 lock to `numbering_policy_id`? (A)
2. Approve the allocator design, including refusing outside a transaction and refusing at the width limit? (B, C, D)
3. Approve the reading of "safe to run again"? (E)
4. Approve auditing counter creation only? (F)
5. Approve no seeder and the proposed N/A list? (H, J)
6. Is `document_numbering_policies` signed off for this table, or do you want 067 closed first?

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to K and questions 1 to 6 are approved as written. That includes editing the 067 lock check and its stand-in test from `policy_id` to `numbering_policy_id` (decision A), the allocator design, auditing counter creation only, no seeder, and the proposed N/A list (to be confirmed with reasons at Step 6). I read question 6 as: proceed with 067 treated as signed off for this table; **067 itself is still not closed** (checkpoint 24 and the PostgreSQL waiver wait for the owner). PostgreSQL (K) is part of the approved recommendation; the waiver is still confirmed at close.

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 Migration, 04 Model and 05 DB integrity.

## Step 3 evidence | 17 December 2026

Built (additive; one approved edit to 067):
- [Migration](../../database/migrations/appointments/2026_12_17_130000_create_document_number_sequences_table.php) (placed next to 067's migration in the folder the concurrent reorganisation uses): the 5 sheet columns plus `clinic_id`. Keys: restrictive key to `clinics`; composite restrictive key (`clinic_id`, `numbering_policy_id`) to the policies' (`clinic_id`, `id`); unique (`numbering_policy_id`, `period_key`); index (`clinic_id`, `numbering_policy_id`). Checks: `period_key` is `ALL` or a year `2000` to `2999`; `current_value` an integer of at least 1; `updated_at` text in `Y-m-d H:i:s`. Triggers: a new counter must start at 1, for an **active, non-archived** policy, with a period that matches its restart rule (never means `ALL`, yearly means a year); an update may only raise the value by exactly 1, only for an active policy, and may not change id, clinic, policy or period; **no delete**. Refuses PostgreSQL; `down()` refuses when rows exist.
- [Model](../../app/Models/DocumentNumberSequences/DocumentNumberSequence.php): no timestamps, nothing mass assignable, update and delete refused (the allocator, built at Step 4, advances counters with one atomic statement). [Factory](../../database/factories/DocumentNumberSequences/DocumentNumberSequenceFactory.php) for tests: starts at 1 and `advancedTo(n)` raises it one step at a time.
- **067 edited as approved (decision A):** the policy service's lock check now looks for `numbering_policy_id` (was `policy_id`), and 067's lock tests now use the real table (another policy's counter does not lock; the policy's own counter does; an unknown table shape still fails closed). 067's access tests: 13 pass. 067 itself is still not closed.
- No seeder (decision H).

Evidence:
- [DocumentNumberSequenceSchemaTest](../../tests/Feature/DocumentNumberSequenceSchemaTest.php): 8 tests, 87 assertions pass: columns and indexes on in-memory SQLite; other-clinic, missing and restrictive-delete keys; 15 invalid insert cases plus the period-must-match-policy rule; counters refused for inactive or archived policies and reactivation works; only +1 moves and identity changes are refused, going back or staying the same refused; the model refuses update, delete and mass assignment; `down()` refuses with rows. PHPStan passes on the model, factory and the 067 service; Pint clean.
- **Not mine, found while testing:** another session has moved the migration files into domain folders, and many existing tests still `require` the old paths (for example `AppointmentSchemaTest`, `AppointmentEventSchemaTest`, `DentistScheduleSchemaTest` and about 20 others) so they now fail with "No such file". This is not caused by 068; I did not edit those tests while the reorganisation is in progress. My new tests locate the migration by pattern. The full-suite run at Step 6 will show where it stands.
- Not yet built: the allocator, audit and the "nothing exposes this table" test (Step 4).

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 Validation, 07 Service, 08 Authorization and 09 Audit as defined for this table. 10 to 21 are still proposed N/A and need the owner's confirmation with reasons at Step 6.

## Step 4 evidence | 17 December 2026

Built: [DocumentNumberAllocator](../../app/Services/DocumentNumberSequences/DocumentNumberAllocator.php), the only writer of the counters (decisions B to F, G):
- **Transaction:** refuses to run outside an open transaction, so a failed document gives its number back; each call issues a new number (the caller must call it once per document and store the result).
- **Policy choice:** the branch's own active policy for the document type, else the clinic-wide active one; none means no number. Policies of another clinic or branch are never used, and the branch must belong to the stated clinic. A closed branch issues nothing.
- **Period:** `ALL` for a policy that never restarts; for a yearly policy the year of the document's moment in the branch's time zone, so a new year starts again at 1.
- **Atomic advance:** one `UPDATE ... RETURNING` statement, the first counter of a period inserted only when missing; the database triggers refuse anything but +1 and refuse counters of inactive policies.
- **Width limit:** a counter that would pass the policy's width (999 at width 3) is refused with an exhaustion error instead of printing a longer number.
- **Audit:** one signed `document_number_sequence.created` event when a counter is created (policy id and period only, no free text); none per number; a failed audit rolls the first number back.
- **Exposure:** no route, controller, page, permission or API mentions the table.

Evidence ([DocumentNumberAllocatorTest](../../tests/Feature/DocumentNumberAllocatorTest.php), 12 tests, 2450 assertions, all pass): counting per policy without skips; rollback gives numbers back (including a first number and its audit); refusal outside a transaction; branch policy before clinic-wide and the fallback when it is switched off; year rollover in the Kabul time zone (19:30 UTC on 31 December is 1 January there) and no rollover for a never-restarting policy; no active policy, another clinic's branch and a closed branch refused; width exhaustion; audit once per period; audit failure rollback; a scan of every route, the Http, routes and frontend sources and the permission catalog finding nothing about the table; the policy listing JSON contains no counter data. With the schema and 067 tests: 33 tests pass. PHPStan passes on the allocator and model; Pint clean.
- **Checkpoint meaning for this table:** 06 Validation = the allocator's input checks (clinic and branch, policy, transaction, width); 07 Service = the allocator; 08 Authorization = policy and branch scoping inside the allocator, with the calling finance services doing user authorization when they exist; 09 Audit = counter creation. 10 HTTP is proposed N/A with 11 to 21 (Step 6).
- **Not done:** the full-suite run and N/A confirmations (Step 6). The reorganisation of migration paths by another session still breaks old tests that this table did not cause. Dev database unchanged.

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting the check that no page or API exposes the table. No checkpoint is ticked by this: 10 to 21 are proposed N/A and wait for the owner's "Confirm N/A" with reasons at Step 6.

## Step 5 evidence | 17 December 2026

The sheet says: no screen; check that no page or API exposes this table directly. Nothing was built in this step. Checks run:
- **Live route table:** `php artisan route:list` lists 428 routes; none has "sequence" in its address, name or handler, and none points to the counter model. The only numbering routes are the seven policy routes of 067.
- **Source search:** the names `document_number_sequence`, `DocumentNumberSequence`, `numbering_policy_id` and `period_key` appear only in the counter model, the allocator, the 067 policy service (its lock check, which only asks whether a counter exists and never returns one) and a comment in the 067 demo seeder. They do not appear in `app/Http`, `routes`, `resources` (pages, components, generated route helpers), `lang`, `config` or `bootstrap`.
- **Automated:** `DocumentNumberAllocatorTest` (Step 4) fails if any route, Http, routes or frontend file mentions the table, if a permission about sequences appears, or if the policy listing JSON contains `current_value`, `period_key`, `numbering_policy_id` or "sequence".
- **What a user can learn:** only the printed number on a later document and the policy's own example. The 067 screen shows an example built from the policy format, never the live counter.
- **Frontend:** no page, component, sidebar item or translation string exists for the counters, so there is no Dari or Pashto text to review for this table. The allocator's error messages are English developer messages that a finance service must translate for users when it uses the allocator.
- **Proposed N/A reasons, for the owner to confirm at Step 6:** 10 HTTP (no route), 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination (nothing to list), 16 React UI (sheet: no screen), 17 Create, 18 Update, 19 Delete / restore (no user can create, edit or delete a counter; only the allocator advances it, and the database forbids deletion), 20 Localization (no user-facing text), 21 Exports (no data to export).
- Dev database unchanged. The older tests broken by another session's migration-path reorganisation are unchanged by this step.

## Step 6 owner confirmation and acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoints 10 to 21 are not applicable for the reasons listed below (no route, nothing listed, no screen, no user create, edit or delete, no user-facing text, no data to export), and the test evidence and its mapping to the sheet are accepted (22 and 23), including the stated gaps and the 114 old-path test failures caused by another session's migration reorganisation, which were not touched.

## Step 6 evidence | 17 December 2026

### Full PHP suite (run after all 068 code and tests)
1339 tests, 1211 passed, **128 failed**. They split into two groups, both unrelated to 068:
- **14 known patient failures** (`$permissions` in `PatientController::show`: PatientContactHttpTest 4, PatientCommunicationMethodHttpTest 3, PatientBranchAccessHttpTest 3, PatientServiceTest 2, PatientAllergyAccessTest 1, PatientAccessHttpTest 1).
- **114 failures from the migration-folder reorganisation by another session.** Every one of them fails with `require(...database/migrations/<file>.php): Failed to open stream: No such file or directory`: tests that load a migration by its old path now that the migrations live in domain folders. I confirmed this by running the failing classes after the full run: 279 tests in the non-patient classes, 73 failures, none with another cause, plus the Country, Currency and Locale classes (41 tests, all path errors). The affected classes include my 065 and 066 schema tests (`AppointmentSchemaTest` 1, `AppointmentEventSchemaTest` 2) and `DentistScheduleSchemaTest` (1), plus country, currency, locale, branch, clinic settings, consent, medical condition, patient schema, soft delete and others. The previous full run (067 Step 6) had only the 14 patient failures, so this appeared after it. **None of the 068, 067, appointment-access, appointment-event-access or numbering tests fail.**
- I did not edit those tests or the migration folders: the reorganisation belongs to another session and may still be in progress. The fix is mechanical (look the migration up by pattern, as my 068 tests do). Say so if you want me to fix my three 065 and 066 tests, or all of them.

### Sheet requirements mapped to tests
| Sheet requirement | Evidence |
|---|---|
| Columns, types, primary key, index, runs on in-memory SQLite | DocumentNumberSequenceSchemaTest: columns, indexes, factory (8 tests) |
| Foreign key to the policy, tenant-safe | Schema keys test: another clinic's policy, missing records, restrictive deletes |
| Protected: no deletion, history preserved | Schema tests: delete refused for counters, policies with counters and clinics; model refuses update and delete; `down()` refuses with rows |
| Only a service writes; no user create, edit or delete route | Allocator exposure tests (routes, sources, permissions, policy JSON); Step 5 route list and source search |
| Service with a transaction; safe to run again | Allocator tests: refuses outside a transaction; rollback gives numbers back; a repeat after rollback re-issues the same number |
| Atomic allocation per scope, year and type; never renumber historical documents | Allocator tests: per-policy counting, branch before clinic-wide, year rollover in the branch time zone, never-restarting policy continues, only +1 allowed by the database, 067 lock refuses format changes once a counter exists, width exhaustion refused |
| No screen | Step 5 check |
| Service writes are correct and repeatable | Allocator tests (12 tests, 2450 assertions) and schema tests (87 assertions) |
| Audit | Allocator test: one signed event per new counter, no free text; failed audit rolls the first number back |

### Not covered, stated plainly
- PostgreSQL: not built or run (SQLite triggers only), as for 064 to 067. The owner's waiver for this table is still to be stated at close.
- No test of two truly simultaneous requests on SQLite (one statement and the unique key settle races; the retry path after a lost insert is not exercised).
- Nothing issues documents yet, so the allocator has no real caller; the finance tables that will call it are later work.
- The development database is unchanged: migrations 062 to 068 and the permission sync are still Pending there.

### Proposed N/A, for the owner to confirm with reasons (no ticks until "Confirm N/A")
10 HTTP (no route exists, by design); 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination (nothing is listed to users); 16 React UI (the sheet says no screen); 17 Create, 18 Update, 19 Delete / restore (no user can create, edit or delete a counter; only the allocator advances it, and the database forbids deletion); 20 Localization (no user-facing text); 21 Exports (no data to export).

## Step 7 close | 17 December 2026

The owner replied **"Approve and close"**. Table 068 `document_number_sequences` is closed on SQLite evidence, with these owner decisions recorded:

- **PostgreSQL waived for this table:** not built or run; SQLite triggers (start at 1, rise by exactly 1, active policy and matching period only, no delete) are the protection. Tables 060 and 062 stay open on the same PostgreSQL blocker.
- Checkpoints 10 to 21 are N/A (no route, no screen, nothing listed, no user create, edit or delete, no user-facing text, no export).
- The allocator has no real caller yet; the finance tables that use it come later. The 067 lock now reads `numbering_policy_id`, so once a counter exists the policy format is locked.
- **067 is not closed by this:** its checkpoint 24 and PostgreSQL waiver are still open.
- The development database was not changed: migrations 062 to 068, the permission sync and the demo seeders are still Pending there and need a backup and the owner's word first.
- Full PHP suite after all code: 1339 tests, 1211 pass; 14 known patient failures plus 114 old-path failures caused by another session's migration-folder reorganisation, left untouched.
- Next table: 069 finding_codes (not opened).

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP (N/A) | [x] 11 Listing (N/A) | [x] 12 Search (N/A)

[x] 13 Sorting (N/A) | [x] 14 Filtering (N/A) | [x] 15 Pagination (N/A) | [x] 16 React UI (N/A)

[x] 17 Create (N/A) | [x] 18 Update (N/A) | [x] 19 Delete / restore (N/A) | [x] 20 Localization (N/A)

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Step 2 approved. Step 3 accepted (03 to 05). Step 4 accepted (06 to 09). Step 5 accepted. Step 6 accepted (10 to 21 N/A, 22, 23). Closed on 17 December 2026 (24). 067 remains open at checkpoint 24.

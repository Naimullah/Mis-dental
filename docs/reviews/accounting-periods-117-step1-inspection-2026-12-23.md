# 117 accounting_periods | Inspection, approval and implementation evidence | 23 December 2026

R2.2 | T07 Finance masters and compensation configuration | Size M (2 working days, 193–194) | Mutable lifecycle. No persistent database migration or permission grant was run.

## Inspection

- **New app:** No accounting period migration, model, route, service, controller or page existed before this work. A repository search for `accounting_periods`, `AccountingPeriod` and accounting period found no implementation.
- **Legacy (`D:\dental\dentalMIS`):** No matching accounting-period table, migration or model was found in the legacy app's app, database, docs, language or resources areas. There are no matching legacy fields to list or map.
- **Dependencies:** `clinics` and `users` have recorded SQLite acceptance. `clinic_legal_entities` has owner acceptance for SQLite only; PostgreSQL verification and final acceptance remain outstanding. This implementation was verified on in-memory SQLite as requested.
- **Existing finance context:** Finance tables and clinic-scoped management access are present. No journal table exists in the current app, so journal date enforcement cannot yet be connected.

## Approval recorded

The owner replied **“approval”** after receiving the proposal. It was taken as approval of the eight proposed columns, statuses `open`, `closing`, `closed`, and the named moves `open → closing → closed` plus controlled `closed → open` reopening. The implementation uses the task's proposed `deleted_at` and SoftDeletes lifecycle. Approval to run this migration against a persistent development database or to grant permissions to a role was not given.

## Implemented

- Additive `accounting_periods` migration with the eight approved columns, `deleted_at`, status and date checks, composite clinic/legal-entity FK, and requested lookup index.
- `AccountingPeriodStatus` enum, soft-deleting model, factory and local/testing-only SQLite demo seeder.
- Default-deny clinic policy and clinic-scoped routes, validated create/update requests, transaction-backed service and signed audit events.
- Overlap rejection per legal entity; closed periods cannot be edited or archived. Named start-closing, close and reopen actions reject invalid moves. Restore checks clinic ownership and date conflicts.
- Clinic page with list, search, status filter, sort, pagination, create/edit, state actions, archive and restore. The page uses the active interface direction for RTL. English falls back to the source labels; Dari and Pashto strings were added.
- Sidebar item and clinic permission catalog entries for view, create and update. No role currently receives these permissions from this change.

## Verification

- `AccountingPeriodTest`: **5 tests, 67 assertions passed**. Covers create/update audit, legal-entity search, named state changes, invalid transition and overlap rejection, cross-clinic links/read/write denial, archive/restore, SQLite constraints and idempotent demo seed.
- PHPStan on the new backend files: **passed, 0 errors**.
- TypeScript check: **passed**.
- Frontend production build: **passed** (2447 modules transformed).
- Frontend tests: the new Dari and Pashto RTL page cases passed. Full run was **539 passed, 1 failed**; the unrelated failure is `tests/frontend/master-data-pages.test.tsx`, identity-document translations permission case expecting “Translations”.
- Migration was exercised through the in-memory SQLite feature tests. No persistent database was changed.

## Open evidence and acceptance

- Clinic role grants are absent, so no clinic administrator can access the new screen until the owner authorizes a grant.
- Journal date restrictions remain unconnected because the app has no journal table yet.
- No real-browser RTL walkthrough was done. Dari and Pashto text needs native review.
- Owner has not accepted this implementation diff or closed table 117. Stop before table 118.

## Micro-checkpoint tracker

All checkpoints remain open pending owner review. The evidence above supports review of 01–20 and 22–23; exports (21) are N/A because no export is defined. Checkpoint 24 is not signed off.

**Evidence / blockers:** SQLite and code checks recorded above; role grant, journal integration, browser/native-language review and owner close remain open.

**Owner/date:** approval received 23 December 2026; implementation close pending.

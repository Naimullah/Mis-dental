# Table 150 `laboratory_case_events` | Inspection and approval request | 27 December 2026

R2.4 · S07 Dental laboratory lifecycle · Size M · 2 days · **Protected (append-only)**

**Status: closed.**

Owner, in chat, 29 December 2026: "Accept build", then "Close table 150". Next table: 151 `laboratory_invoices`.

## Inspection

### New app

| Item | Found |
| --- | --- |
| Migration, model, factory, seeder | none |
| Policy, request, service, controller, route, page | none |
| `laboratory_case_events` in the development database | not present |
| Already refers to it | nothing |
| Another session building it | none seen in the session list |

The case status changes of table 148 (`LaboratoryCases`: create, send, receive, fit, cancel, remake) are where events would be written. They keep an audit record today, but no readable history.

The closest built pattern is table 066 `appointment_events`: written only by the status actions, no create route, database refuses update and delete.

### Legacy (`D:\dental\dentalMIS`)

No laboratory case event, log or status history table was found by search of its code, migrations and routes. Its PostgreSQL database was not opened. Nothing to map or import.

### Needed tables

All three exist in the development database (read-only check; `quick_check` ok). No needed table is missing.

| Table | Rows | Written sign-off (SQLite) |
| --- | --- | --- |
| `clinics` | 2 | 5 December |
| `users` | 11 | recorded in [Dental-MIS-v5.1-CRUD-inspection.md](Dental-MIS-v5.1-CRUD-inspection.md) |
| `laboratory_cases` | 0 | closed 27 December |

None of these covers PostgreSQL.

## Proposed columns

The eight `[proposed]` columns of the sheet, with one change.

| Column | Proposed rule |
| --- | --- |
| `id`, `clinic_id`, `case_id` | `(clinic_id, case_id)` references the same clinic's case |
| `previous_status` | **optional** (sheet: required), empty only for a case's first event, because a new order has no earlier status |
| `new_status` | required; the six case statuses |
| `actor_user_id` | required; the signed-in user |
| `note` | optional, up to 500, sensitive, never logged |
| `occurred_at` | required, UTC, set by the server only |

No `branch_id` (the branch comes from the case) and no `deleted_at`. Indexes: `clinic_id`, `(clinic_id, case_id, occurred_at)`, `actor_user_id`.

## Proposed rules

1. **Events are written only by the case actions**, in the same transaction: create, send, receive, fit, cancel and remake. A remake writes two: the original to `remake`, and the new case to `ordered`. Editing a case writes none. **No create route**, so nobody can type history.
2. **Append-only.** The database refuses update, delete and replace. It also requires each event to match the case's current status and to follow its previous event.
3. A wrong step is never edited; history only gains later events.
4. **Note:** offered on **Cancel case** and **Request remake** only. It is shown only with the sensitive patient data permission, like case notes.
5. Cases that existed before this table get no invented history; theirs starts at their next change. The development database has none.
6. One audit record per event (status names only), besides the case's own.

## Proposed access

One new permission, `clinic.laboratory_case_events.view`; default deny, no role granted by the build. It also needs view access to the case and its patient in that branch. No create, update or delete permission: the sheet's "create" is covered by the case create and update permissions that already control the actions.

## Screen and tests

- A read-only **History** page opened from a case: time, from, to, person, note. Filters for status, person and date range (branch time), newest or oldest first, pagination. English, Dari, Pashto, right to left; loading, empty, error and access-denied states. No exports.
- Tests: each action writes the right audited event, a failed audit rolls the case change back, another clinic's case refused, update, delete and replace fail, note hidden without permission and never in the audit, permission and branch denial, filters and pagination. Browser check on a copy.
- PostgreSQL gets constraints and guards in the migration, untested without a disposable database.

## For the owner to decide

Approve the columns with `previous_status` optional for the first event, rules 1 to 6 and the access above.

Approval does not cover a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 27 December 2026: "Approve as recommended".

## Implementation

Migration (with database guards), append-only model, factory, opt-in demo seeder, history recorder used by the case actions, policy, read-only controller and route, a History page opened from each case, a note field on Cancel case and Request remake, and Dari/Pashto labels. One `clinic.laboratory_case_events.view` permission is defined; it is not synced or granted.

Choices made during the build:

- Writing a note needs the same sensitive patient data permission as reading it. Without it, Cancel case still only asks for confirmation.
- `note` was added to the values never flashed back after a failed request (applies to every form with that field name).
- The case actions now need the new table. **Where the code runs before the migration is applied, creating and moving cases fails.**

## Checks

- `tests/Feature/LaboratoryCaseEventTest.php`: 7 passed; all 43 laboratory server tests passed. Laboratory screen tests: 25 passed.
- Full server suite (29 December): 2102 tests, 2096 passed, 4 skipped, 2 failed, both outside this table: `RolePermissionConcurrencyTest` (a child process did not get ready) and `TreatmentPlanItemDemoSeederTest` (it looks for "1500" in audit data that holds random hashes). Both classes passed when run again. A first run also had errors of these two kinds in this area.
- Full screen suite: 692 passed, 1 failed (`master-data-pages`, identity document type translations; recorded as failing before table 147).
- PHPStan was clean on the new test and model; its one report on the other new files was in the test and is fixed. Pint, `tsc` and the production build passed; lint reported nothing.
- Browser, on a copy of the development database, signed in by a temporary local script without a password: cancel with a note, the History page, and Dari right to left; no console errors. Not clicked: filters, pagination, remake note and Pashto (covered by tests).
- The development database was not written during the build; see below for the later apply.
- Not run: PostgreSQL. Dari and Pashto need native review.

## Still open, each needing the owner's word

Commit and push.

## Development database

Owner, in chat, 29 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-150-laboratory-case-events-20261229-084242.sqlite`, integrity ok.
- Applied only `2026_12_27_180000_create_laboratory_case_events_table`: migrations 187 to 188, tables 182 to 183, 4 triggers, no rows (there are no cases yet). Integrity ok, no foreign key violations. Permissions (447) and grants (780) unchanged by this step. 15 other migrations stay pending.

Owner, in chat, 29 December 2026: "Sync it". Backup `database/backups/database-before-laboratory-case-event-permission-sync-20261229-084327.sqlite`, integrity ok. `clinic.laboratory_case_events.view` added through the app's catalog service, limited to this one (id 448; permissions 447 to 448). Grants unchanged at 780; no role holds it.

Owner, in chat, 29 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-case-event-role-grant-20261229-084350.sqlite`, integrity ok. `clinic_admin` granted `clinic.laboratory_case_events.view` through the app's matrix service, limited to this one (grants 780 to 781), no revocations.

# Table 152 `laboratory_case_teeth`: inspection, proposal and build record (2026-12-29)

Sheet: R2.4, S07 dental laboratory lifecycle, size S (1 day, working day 267). Needs `laboratory_cases`, `teeth`. Used later by no other table.

**Status: CLOSED.** The owner accepted the build and closed the table on 2026-12-29: "Accept and close 152". Development database apply was approved later (see below); permission sync was approved later too, and so was the role grant to clinic admin; commit and push was approved last. Next table: 153 (not started).

## Inspection before the build

- Nothing was built: no file, commit, stash or worktree held this table, and the development database had no such table.
- The legacy system has no link between laboratory work and teeth (its laboratory report has a "Teeth" heading only).
- `teeth` holds 52 rows and `tooth_number_mappings` 156 rows over 3 numbering systems. No written sign-off for `teeth` is on record.
- The v5 catalog gives two columns, `case_id` and `tooth_id`.

## Proposal and approval

| Item | Proposal |
| --- | --- |
| Columns | `case_id` and `tooth_id` as the key, `clinic_id` (review addition), `deleted_at`; no created_by or created_at |
| Clinic safety | A link can only join a case of its own clinic |
| When teeth can change | Only while the case is `ordered`; after sending they are frozen |
| Remove and restore | Only while `ordered`, both audited; no permanent delete (re-adding a removed tooth restores it) |
| No teeth | Allowed, and the case can still be sent |
| Remake | The new case copies the current teeth |
| Closed patient | No changes |
| Screen | A tooth chooser inside the case form, in the clinic's numbering system; teeth shown on the case list; no separate page |
| Access | `clinic.laboratory_case_teeth.view`, `.create` (add), `.update` (remove and restore); default deny |
| `teeth` sign-off | None on record; approval means building on it anyway, as for table 085 |

The owner answered: **"Approve as recommended"**. The approval covers the build in this folder and on copies of the database. It does not cover a development database write, permission sync, role grant, commit or push.

## What was built

- Migration `database/migrations/laboratory/2026_12_29_130000_create_laboratory_case_teeth_table.php`: key `(case_id, tooth_id)`, clinic-safe foreign key to the case, database guards for SQLite and PostgreSQL (insert and change only while ordered, fixed identity, no delete, no replace). `down()` refuses while rows exist.
- Model, factory and opt-in demo seeder (`LaboratoryCaseToothSeeder`, local and testing only).
- `LaboratoryCaseToothPolicy`, `LaboratoryCaseTeeth` service, `tooth_ids` in the case request. Writes run inside the case transaction; audit records ids only.
- No new route: `tooth_ids` travels with case create and update.
- Case page: tooth chooser in the form, teeth on the list, Dari and Pashto for the two new sentences.
- Only this table's lines were added to `Permission.php`, `config/permissions.php` and the two language files.

## Checks

| Check | Result |
| --- | --- |
| `LaboratoryCaseToothTest` (in-memory SQLite, migration included) | 7 passed, 107 assertions |
| All laboratory server tests | 58 passed |
| Full server suite | 2140 tests: 2135 passed, 5 skipped, 0 failed (one closed-patient assertion was added to this table's test while it ran; that file passed again on its own) |
| Screen tests | 715 of 716 passed; the one failure is the known `master-data-pages` identity document type translation test |
| PHPStan on the changed PHP files, Pint, TypeScript, lint | passed |
| Production build | built |
| `vp check` formatting | reports the case page and its test; it also reports untouched laboratory files, so nothing was reformatted |

Browser check on a throwaway copy of the development database (migration, two demo seeders and the three permissions added to the copy only):

- Teeth 11, 21 and 36 saved and shown on the list; 21 then removed.
- After sending, all 52 boxes were disabled, 11 and 36 stayed ticked, and only expected date and notes remained editable.
- Dari right to left showed the chooser and its labels. Pashto was checked by the screen test only. No console errors.

## Acceptance checkpoints not applicable

Search, sorting, filtering, pagination and exports: a case has at most a few teeth, shown with the case.

## Not done

- PostgreSQL guards are written but not run.
- Before the migration was applied (see below), "Request remake" would have failed on the development database.

## Development database

Owner, in chat, 29 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-152-laboratory-case-teeth-20261229-123646.sqlite`, integrity ok.
- Only `2026_12_29_130000_create_laboratory_case_teeth_table` was applied (by path). Other pending migrations were left alone.
- After: integrity ok, no foreign key problems, migrations 190 to 191, table present with 4 triggers, no rows. Permissions (457) and grants (794) unchanged.

Owner, in chat, 29 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-case-tooth-permission-sync-20261229-124539.sqlite`, integrity ok. The three `clinic.laboratory_case_teeth.*` permissions were added through the app's catalog service, limited to these three (ids 458 to 460; permissions 457 to 460). Grants unchanged at 794; no role holds them.

Owner, in chat, 29 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-case-tooth-role-grant-20261229-124610.sqlite`, integrity ok. `clinic_admin` granted the three permissions through the app's matrix service, limited to these three (grants 794 to 797), no revocations.

Owner, in chat, 29 December 2026: "Commit and push 152". Only this table's lines in the shared files were committed; other sessions' uncommitted changes stayed out.

## Open for the owner

Nothing for this table.

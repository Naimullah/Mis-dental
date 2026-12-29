# Table 154 `laboratory_service_translations`: inspection, proposal and build record (2026-12-29)

Sheet: R2.4, S07 dental laboratory lifecycle, size S (1 day, working day 270), mutable. Needs `clinics`, `laboratory_service_catalog`, `locales`. Used later by no other table. Next on the sheet: 155 `inventory_lots` (another session's files for it are uncommitted in this folder).

**Status: ACCEPTED AND CLOSED** on 29 December 2026. The development database has the table, permissions and clinic admin grant. The owner approved commit and push.

## Inspection

- New app: no migration, model, service, route, page or table, and no commit or stash held one.
- Legacy `D:\dental\dentalMIS`: no matching table or fields found. The v5 catalog does not list this table, so the sheet is the only definition.
- Signed off: `clinics`, `laboratory_service_catalog` (table 147, closed 27 December), `locales` (accepted 7 December).

## Proposal (following table 130, inventory item translations)

1. Columns: the sheet's five, plus `deleted_at`. Key is service and language; a translation joins only a service of its own clinic.
2. Languages: only those enabled for the clinic.
3. Shown name: the reader's language, then the clinic default, then the service's own name. Description: reader, then clinic default, then empty.
4. Shown on the service list and on case lines and their service chooser. Search and sorting on the list use the shown name.
5. Fields inside the service form. Clearing both removes; a name again restores. A description needs a name. An archived service keeps its translations, not editable.
6. Access: `clinic.laboratory_service_translations.view`, `.create`, `.update` (covers removal and restore). Without view the service pages show the service's own name. No role granted.
7. Exception to 6: whoever can see a case line sees its translated name.
8. Not applicable: separate list, filtering, pagination, exports.
9. Tests: the sheet's four, restore, a disabled language, each permission, database guards.

Approval covers building in this folder and on database copies; not a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 29 December 2026: "Approve as recommended".

## Built

Migration with guards, model, factory, opt-in demo seeder, policy, translation service, validation, fields in the service form, translated names on the service list and case lines, three permission definitions, Dari and Pashto strings. A translation-only change writes no service audit record. A refused translation undoes the whole save.

## Checks

| Check | Result |
| --- | --- |
| Table 154 server tests | 8 passed |
| Laboratory screen tests | 39 passed |
| All screen tests | 741 of 742 passed; the one failure is the known `master-data-pages` identity document type translation test |
| PHPStan on the changed PHP files, Pint, TypeScript, lint | passed |
| Production build | built |
| Full server suite | 2201 tests on a frozen copy of this folder: 2194 passed, 5 skipped, 2 not passing, both from another session's unfinished table 162 (`TreatmentSessionAccessTest`, `ClinicRoomAccessTest`) |

Browser, on a copy of the development database as the clinic administrator: added Dari and Pashto names in the form, switched to Dari, the list showed the Dari name right to left; no console errors. The case-line page was checked by server test only.

## Not done

- PostgreSQL guards are written but not run.
- Before the migration was applied (see below), the laboratory services page and the case lines page would have failed on the development database.
- Dari and Pashto wording needs native review.

## Development database

Owner, in chat, 29 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-154-laboratory-service-translations-20261229-142619.sqlite`, integrity ok.
- Only `2026_12_29_170000_create_laboratory_service_translations_table` was applied (by path).
- After: integrity ok, no foreign key problems, migrations 192 to 193, table present with 3 guards, no rows. Permissions (463) and grants (800) unchanged.

Owner, in chat, 29 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-service-translation-permission-sync-20261229-142644.sqlite`, integrity ok. The three `clinic.laboratory_service_translations.*` permissions were added through the app's catalog service, limited to these three (ids 464 to 466; permissions 463 to 466). Grants unchanged at 800; no role holds them.

Owner, in chat, 29 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-service-translation-role-grant-20261229-142816.sqlite`, integrity ok. `clinic_admin` granted the three permissions through the app's matrix service, limited to these three (grants 800 to 803), no revocations.

## Owner sign-off · 29 December 2026

The owner wrote “Close table 154 and 160”. Acceptance covers the documented build and its recorded limitations. The 17 server and 14 screen tests of tables 154 and 160 passed again at closing.

## Open for the owner

Nothing for this table. The owner wrote “Commit and push 154”; only this table's lines in the shared files were committed.

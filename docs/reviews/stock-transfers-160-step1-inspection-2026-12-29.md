# Table 160 `stock_transfers`: inspection, proposal and build record (2026-12-29)

Sheet: R2.4, S08 purchasing, goods receipt and stock operations, size M (working days 280-281), mutable. Needs `clinics`, `stock_locations`, `users`. Used later by `stock_transfer_items`, `stock_transactions`. Next on the sheet: 161 `stock_transfer_items`.

## Inspection

- New app: no migration, model, route, service or page.
- Legacy `D:\dental\dentalMIS`: no matching table or fields found.
- Signed off: `clinics`, `stock_locations` (table 125, 24 December), `users` (5 December, SQLite).
- The catalog allows `transfer_no` 64 and `status` 24; the sheet's 40 and 40 are used.
- The sheet marks `shipped_at` required, which a requested transfer cannot satisfy.

## Proposal

1. The sheet's ten columns, with `shipped_at` optional and required once shipped or received, plus `deleted_at`. `transfer_no` is typed by the user, unique in the clinic (archived included), then fixed.
2. Two different active locations of one clinic, in one branch or two.
3. new → requested (either end); requested → approved (source); requested or approved → cancelled (either end); approved → shipped (source); shipped → received (destination).
4. No cancel after shipping. Only requested transfers are edited or archived.
5. Works now: create, edit, cancel, archive, restore. Approve waits for table 161; ship and receive wait for stock transactions.
6. `clinic.stock_transfers.view`, `.create`, `.update`, `.approve`, `.cancel`, per branch. No role granted. The same person may request and approve.
7. A location on an open transfer cannot be deactivated or archived.
8. Branch list with search, filters, pagination; English, Dari, Pashto. Tests for the sheet's five, branch access, archive and restore, database guards.

Approval covers building in this folder and on database copies; not a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 29 December 2026: "Approve as recommended".

## Built

Migration with guards, enum, model, factory, opt-in demo seeder, retention config, policy, request, service, controller, routes, page, sidebar entry, five permission definitions, Dari and Pashto strings.

- The database accepts only requested and cancelled. A later migration must open the other states.
- There is an approve route that always refuses; there are no ship or receive routes, only disabled buttons on states that cannot yet occur.
- A branch worker choosing a destination sees the names of other branches' active locations.
- Deactivation is refused for a location on an open transfer. Archiving already requires an inactive location.

## Checks

| Check | Result |
| --- | --- |
| Table 160 server tests | 9 passed |
| Table 160 screen tests | 6 passed |
| All screen tests | 756 of 757 passed; the one failure is the known `master-data-pages` identity document type translation test |
| Pint, TypeScript, lint, production build | passed |
| PHPStan | passed on the new files; `StockLocations.php` reports 4 findings that its committed version also reports |
| Full server suite | 2201 tests on a frozen copy of this folder: 2194 passed, 5 skipped, 2 not passing, both from another session's unfinished table 162 (`TreatmentSessionAccessTest`, `ClinicRoomAccessTest`) |

Browser, on a copy of the development database as the clinic administrator: created a transfer, saw Approve disabled with its reason, switched to Dari (right to left), cancelled it; no console errors.

## Not done

- PostgreSQL guards are written but not run.
- Dari and Pashto wording needs native review.
- On the development database nobody can open the page until the permissions are synced and granted. Stock location deactivation is unaffected, as the check is skipped without the table.

## Development database

Owner, in chat, 30 December 2026: “Apply 160 to the development database”. Backup `database/backups/database-before-160-stock-transfers-20261230-032529.sqlite`, integrity ok. Only `2026_12_29_180000_create_stock_transfers_table` was applied (by path). After: integrity ok, no foreign key problems, migrations 198 to 199, table present with 4 guards, no rows. Permissions (491) and grants (828) unchanged; the 5 stock transfer permissions are not synced.

## Owner sign-off · 29 December 2026

**Accepted and closed.** The owner wrote “Accept and close table 160, and approve table 163 as recommended,” on 29 December 2026. Acceptance covers the documented build and its recorded limitations. Approval, shipping and receiving remain blocked pending the related lines and stock workflows. Deployment, permission sync, role grants, commit and push remain separate.

The owner repeated the closure with “Close table 154 and 160” the same day. The 17 server and 14 screen tests of both tables passed again.

## Permission sync · 30 December 2026

Owner, in chat: “Sync them”. A backup `database/backups/database-before-stock-transfer-permission-sync-20261230-032601.sqlite` was taken first, integrity ok. The 5 `clinic.stock_transfers.*` permissions were added through the app's catalog service, limited to these (ids 492 to 496; permissions 491 to 496). Grants unchanged at 828; no role holds them.

## Role grant · 30 December 2026

Owner, in chat: “Grant to clinic admin”. Backup `database/backups/database-before-stock-transfer-role-grant-20261230-032629.sqlite`, integrity ok. `clinic_admin` was granted the 5 permissions through the app's matrix service, limited to these (grants 828 to 833), no revocations.

## Commit and push · 30 December 2026

Owner, in chat: “Commit and push 160”. Only this table's lines in the shared files were committed, on top of tables 154 to 159.

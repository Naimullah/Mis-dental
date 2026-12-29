# Table 153 `laboratory_invoice_items`: inspection, proposal and build record (2026-12-29)

Sheet: R2.4, S07 dental laboratory lifecycle, size M (2 days, working days 268-269), protected lifecycle. Needs `clinics`, `laboratory_cases`, `laboratory_invoices`. Used later by no other table.

**Status: CLOSED.** The owner closed the table on 2026-12-29: "Close table 153". Development database apply was approved later (see below); permission sync was approved later too; so was the role grant to clinic admin; commit and push was approved last. Next table on the sheet: 154 `laboratory_service_translations` (not started).

## Inspection before the build

- Nothing was built: no migration, model, route, service, page, commit, stash or development database table.
- No matching legacy table was found in `D:\dental\dentalMIS`, so there is nothing to map or migrate.
- `clinics` (signed off 5 December), `laboratory_cases` (closed 27 December) and `laboratory_invoices` (closed 29 December) exist.
- The v5 catalog differs from the sheet (`case_id` optional, `description` required 250, lower precision). The sheet is followed.

## Proposal and approval

1. The sheet's 8 columns, nothing added.
2. Every line needs a case.
3. A case of the same clinic and laboratory as the bill, already sent to it, including cancelled and remade cases that were sent. A case can appear on more than one line or bill, and the screen says so.
4. Quantity above 0, unit cost 0 or more. The server calculates the line total, rounded to the currency's decimals; a unit cost with too many decimals is refused. Lines use the bill's currency.
5. Approving a bill needs lines that add up to its total. This changes table 151.
6. Lines change only while the bill is a draft. A bill with lines cannot change laboratory.
7. Removing a draft line deletes it permanently; its amounts stay in the audit record.
8. `clinic.laboratory_invoice_items.view`, `.create`, `.update` (covers removal), each also needing bill view. No role granted.
9. These permissions show case number, work type and branch for matching cases across the clinic, with no patient name, without laboratory case access.
10. Lines of each bill with search by case number and pagination; English, Dari, Pashto, right to left. Sorting, filtering and exports not applicable to lines inside one bill.
11. Tests: the sheet's four, the case rules, the matching total, frozen lines, each permission and database guards.

The owner answered: **"Approve as recommended"**. The approval covers the build in this folder and on copies of the database. It does not cover a development database write, permission sync, role grant, commit or push.

## What was built

- Migration `2026_12_29_160000_create_laboratory_invoice_items_table`: the table, its guards, and two guards added to `laboratory_invoices` (matching total on approval; laboratory fixed once lines exist). SQLite and PostgreSQL. `down()` refuses while rows exist.
- Model, factory, opt-in demo seeder, policy, request, service, controller and routes (added to `routes/laboratory-invoices.php`).
- Table 151: `LaboratoryInvoices` refuses approval without matching lines and a laboratory change with lines; the list has an "Invoice lines" button; three of its tests now add a line before approving.
- **The lines are their own page** (`clinic/laboratory-invoices/items`), like case lines, not a pop-up window as the proposal's wording said.
- The case chooser lists every case sent to the bill's laboratory, newest first, without a limit.

## Checks

| Check | Result |
| --- | --- |
| Laboratory invoice and line server tests | 17 passed |
| All laboratory server tests | 67 passed |
| Full server suite | 2175 tests: 2170 passed, 5 skipped, 0 failed |
| Screen tests | 738 of 739 passed; the one failure is the known `master-data-pages` identity document type translation test |
| PHPStan on the changed PHP files, Pint, TypeScript, lint | passed |
| Production build | built |

Browser check on a throwaway copy of the development database (migration, three demo seeders, the case marked sent and the three permissions added to the copy only): approval refused without lines; a line added; approved; lines then had no add, edit or remove buttons; Dari right to left; no console errors. Pashto was checked by the screen test only.

## Not done

- PostgreSQL guards are written but not run.
- Before the migration was applied (see below), "Approve" on a laboratory invoice would have failed on the development database.
- **Until the three permissions are granted, nobody can add lines, so no bill can be approved.**
- Dari and Pashto need native review. The draft-only sentence says "پیش‌نویس" while the status "Draft" says "مسوده".

## Development database

Owner, in chat, 29 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-153-laboratory-invoice-items-20261229-134250.sqlite`, integrity ok.
- Only `2026_12_29_160000_create_laboratory_invoice_items_table` was applied (by path).
- After: integrity ok, no foreign key problems, migrations 191 to 192, table present with 6 guards, no rows. Permissions (460) and grants (797) unchanged.

Owner, in chat, 29 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-invoice-item-permission-sync-20261229-134328.sqlite`, integrity ok. The three `clinic.laboratory_invoice_items.*` permissions were added through the app's catalog service, limited to these three (ids 461 to 463; permissions 460 to 463). Grants unchanged at 797; no role holds them.

Owner, in chat, 29 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-invoice-item-role-grant-20261229-134351.sqlite`, integrity ok. `clinic_admin` granted the three permissions through the app's matrix service, limited to these three (grants 797 to 800), no revocations.

Owner, in chat, 29 December 2026: "Commit and push 153". Only this table's lines in the shared files were committed; other sessions' uncommitted changes stayed out.

## Acceptance

Owner, in chat, 29 December 2026: "Approve", after the build report; read as accepting the build. It was given while the full server suite was still running. Then: "Close table 153".

## Open for the owner

Nothing for this table.

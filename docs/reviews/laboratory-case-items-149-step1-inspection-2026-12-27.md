# Table 149 `laboratory_case_items` | Inspection and approval request | 27 December 2026

R2.4 · S07 Dental laboratory lifecycle · Size M · 2 days · **Mutable**

**Status: closed.**

Owner, in chat, 27 December 2026: "Accept build", then "Close table 149". Next table: 150 `laboratory_case_events`.

## Inspection

### New app

| Item | Found |
| --- | --- |
| Migration, model, factory, seeder | none |
| Policy, request, service, controller, route, page | none |
| `laboratory_case_items` in the development database | not present |
| Already refers to it | `LaboratoryServices::CONSUMERS` (table 147) refuses to archive a service that a case item uses |
| Another session building it | none seen in the session list |

Two things Step 3 must change:

- **Column name conflict.** Table 147 looks for `laboratory_service_id`. The sheet and the v5 catalog say `lab_service_id`.
- `tests/Feature/LaboratoryServiceTest.php:161` creates its own stand-in `laboratory_case_items` table. With the real migration that fails ("table already exists"), so the test needs a real line.

### Legacy (`D:\dental\dentalMIS`)

No laboratory table was found in its code, migrations or language files beyond a "Laboratory" label. That app is set to PostgreSQL; the database was not opened. The legacy order export in `D:\dental` (headings only) has one cost per order and no line items. Nothing to map or migrate.

### Needed tables

All four exist in the development database (read-only check; `quick_check` ok). No needed table is missing.

| Table | Rows | Written sign-off (SQLite) |
| --- | --- | --- |
| `clinics` | 2 | 5 December |
| `currencies` | 155 | 7 December |
| `laboratory_cases` | 0 | closed 27 December |
| `laboratory_service_catalog` | 0 | closed 27 December |

None of these covers PostgreSQL. There are no laboratories, services or cases in the development database yet, so a browser check needs a copy with test rows.

## Proposed columns

The eight `[proposed]` columns of the sheet, plus `deleted_at`.

| Column | Proposed rule |
| --- | --- |
| `id`, `clinic_id`, `case_id` | fixed after creation; `(clinic_id, case_id)` references the same clinic's case |
| `lab_service_id` | required; `(clinic_id, lab_service_id)`; the service must belong to the case's laboratory and be active when chosen |
| `description` | optional, up to 2,000; never logged |
| `quantity` | above 0, up to 999,999.9999 |
| `quoted_unit_cost` | 0 to 99,999,999,999.9999; no more decimals than the currency allows |
| `currency_code` | an active currency when chosen |
| `deleted_at` | removal mark; the sheet proposes it |

The sheet is followed where the v5 catalog differs (there the service is optional and the description required, up to 250).

Indexes: `clinic_id`, `(clinic_id, case_id)`, `(clinic_id, lab_service_id)`, `currency_code`.

## Proposed rules

1. **Use the sheet's name `lab_service_id`** and change the table 147 archive check to match. A service stays protected even if its only line was removed.
2. **The cost is what the laboratory charges the clinic.** Choosing a service fills in its current price and currency; both can be changed. The line keeps its own copy, so later catalog changes do not touch it. It never reaches the patient's invoice.
3. **Rounding:** a unit cost with too many decimals is refused, not rounded. A line total (quantity × unit cost) is rounded half up to the currency's decimals, shown only, not stored. Case totals are per currency, with no conversion.
4. **When lines can change:**

   | Case status | Add, remove, restore, service, quantity, description | Unit cost and currency |
   | --- | --- | --- |
   | ordered | yes | yes |
   | sent, received | no | yes (a quote often arrives later) |
   | fitted, remake, cancelled | no | no |

5. A case with lines (not removed) **cannot move to another laboratory**. Remove the lines first. A removed line can be restored only if its service still belongs to the case's laboratory.
6. A **remake starts with no lines**, so no charge is copied without someone entering it.
7. A case **can be sent with no lines**.
8. A closed (deceased or merged) patient record: no changes to lines.

The database also guards rules 1, 4 and 5, with PostgreSQL written but not run.

## Proposed access

`clinic.laboratory_case_items.view`, `.create`, `.update`; default deny, no role granted by the build. Each also needs view access to the laboratory case and its patient in that branch. `update` covers edit, remove and restore. Anyone who can view lines sees the costs. No permanent delete.

## Screen and tests

- Lines open from a case on the Laboratory cases page: list, form, search by service or description, pagination, totals per currency. English, Dari, Pashto, right to left; loading, empty, error and access-denied states. No exports.
- Tests: audited create and update, another clinic's case and service refused, another laboratory's service refused, currency decimals and rounding, status rules, laboratory change blocked, permission and branch denial, database guards. Browser check on a copy.

## For the owner to decide

Approve the eight columns plus `deleted_at`, with their limits, rules 1 to 8 and the access above.

Approval does not cover a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 27 December 2026: "Approve as recommended".

## Implementation

Migration (with database guards), model, factory, opt-in demo seeder, policy, request, service, controller, routes, a lines page opened by a "Case lines" button on each case, and Dari/Pashto labels. Three `clinic.laboratory_case_items.*` permissions are defined; none is synced or granted.

Changes to earlier tables, as approved:

- Table 147: the archive check now looks for `lab_service_id`; its test writes a real line instead of a stand-in table.
- Table 148: the laboratory of a case with lines cannot be changed (service and a database trigger on `laboratory_cases`).

Choices made during the build:

- `description` was added to the values never flashed back after a failed request (applies to every form with that field name).
- A service or currency retired after it was chosen stays on its line.
- Lines are listed on their own page, not in a popup on the cases page.

## Checks

- `tests/Feature/LaboratoryCaseItemTest.php`: 8 passed. `tests/frontend/laboratory-case-items.test.tsx`: 7 passed.
- Full server suite: 2095 tests, 2091 passed, 4 skipped, 0 failed. It was started just before a small type-only fix in the service; the 8 line tests passed again after it.
- Full screen suite: 686 passed, 1 failed (`master-data-pages`, identity document type translations; recorded as failing before table 147).
- Pint, `tsc`, lint and the production build passed. PHPStan passes on the new service and controller; it still reports two notices on the raw trigger statements of the new migration (same kind as table 148) and older notices in `LaboratoryServiceTest.php`.
- Browser, on a copy of the development database, with a temporary local script that signed in the demo clinic administrator without a password: the lines page, adding a line (price filled from the service, total correct) and Dari right to left; no console errors. Not clicked in the browser: edit, remove, restore and Pashto (covered by tests).
- The development database was not written during the build; see below for the later apply.
- Not run: PostgreSQL. Dari and Pashto need native review; where a label already existed ("line" as ردیف or سطر) it was reused, which differs from the new wording (قلم).

## Commit

Owner, in chat, 27 December 2026: "Commit and push 149", on `fix/privileged-account-email`. Unrelated uncommitted changes in the folder were left out.

## Development database

Owner, in chat, 27 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-149-laboratory-case-items-20261227-151346.sqlite`, integrity ok.
- Applied only `2026_12_27_170000_create_laboratory_case_items_table`: migrations 186 to 187, tables 181 to 182, 5 triggers (one on `laboratory_cases`), no rows. Integrity ok, no foreign key violations. Permissions (440) and grants (773) unchanged. 15 other migrations stay pending.

Owner, in chat, 27 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-case-item-permission-sync-20261227-151422.sqlite`, integrity ok. Three `clinic.laboratory_case_items.*` permissions added through the app's catalog service, limited to these three (441 to 443; permissions 440 to 443). Grants unchanged at 773; no role holds them.

Owner, in chat, 27 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-case-item-role-grant-20261227-151445.sqlite`, integrity ok. `clinic_admin` granted the three permissions through the app's matrix service, limited to these three (grants 773 to 776), no revocations.

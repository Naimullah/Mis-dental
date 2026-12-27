# Table 146 `dental_laboratories` | Inspection and approval request | 27 December 2026

R2.4 · S07 Dental laboratory lifecycle · Size M · 2 days · **Mutable**

**Status: closed.**

## What exists and what is missing

The sheet reports this table as partly done. The only thing found is that the suppliers service already refuses to archive a supplier that a laboratory uses (`app/Services/Inventory/Suppliers.php`, `hasDependencies`). It takes effect once the table exists.

Missing: migration, model, route, service, page, permissions and tests. No other branch, worktree or session holds any of them, and the development database has no such table.

- **Legacy (`D:\dental\dentalMIS`):** no laboratory table in its migrations or SQLite files; its localization notes record no laboratory screen. Nothing to map.
- **Dependencies:** `clinics` (signed off 5 December), `countries` (6 December) and `suppliers` (table 126, 24 December). These are SQLite sign-offs.
- **Pattern to follow:** table 126 suppliers, which has the same owner, contact fields and states.

## Proposed columns

The ten `[proposed]` columns and the three review additions on the sheet, plus `deleted_at`.

| Column | Proposed rule |
| --- | --- |
| `id`, `clinic_id` | Fixed after creation |
| `code` | 1 to 40 of `A-Z 0-9 _ . / -`; unique in the clinic, archived rows included; fixed after creation |
| `name` | Required, up to 180 |
| `supplier_id` | Optional; `(clinic_id, supplier_id)` references the same clinic's supplier |
| `country_code` | Required; an active country when chosen |
| `phone_e164`, `email` | Optional; phone in `+` international form |
| `status` | `active` (default) or `inactive` |
| `created_at` | Set by the server |
| `contact_name` | Optional, up to 160 |
| `address_text` | Optional, up to 500 |
| `notes` | Optional, up to 2,000 |
| `deleted_at` | Archive mark |

Indexes: `(clinic_id, supplier_id)` and `(clinic_id, country_code)`.

## States and allowed changes

- **Deactivate:** active to inactive. **Activate:** inactive to active.
- **Archive:** inactive only. **Restore:** returns as inactive, after checking the code and country.
- A state change alters nothing else. No permanent delete.
- Archive is refused when a later table (service catalog, cases, invoices) uses the laboratory, or when it is held or has a protected code in configuration (both lists start empty).

## Proposed rules

1. A newly chosen supplier must be active and not archived. One blocked or retired later stays on the laboratory.
2. A laboratory belongs to the whole clinic, not to one branch.
3. Phone and email are sent only to accounts that may update, and never reach logs, audit records or refused-form responses.
4. Audit records hold the event, not the typed values.

## Proposed access

`clinic.dental_laboratories.view`, `.create`, `.update`; default deny, no role granted. As with suppliers, the clinic-administration check applies and `update` covers activate, deactivate, archive and restore. Later laboratory screens will show names under their own permissions.

## Screen and tests

- One clinic page: list, form, search by code or name, filters for status, country and supplier, sorting, pagination, one named button per action. English, Dari, Pashto, right to left. No exports.
- Tests: audited create and update, another clinic's supplier and rows refused, duplicate code, invalid state change, permission denial, contact secrecy, database guards. Browser check on a copy.
- PostgreSQL gets constraints and guards in the migration, untested without a disposable database.

## For the owner to decide

Approve the columns with their limits, the three review additions, the states and allowed changes, rules 1 to 4 and the access above.

Approval does not cover a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 27 December 2026: "Approve as recommended".

## Implementation

Migration (with database guards), status enum, model, factory, opt-in demo seeder, retention settings, policy, request, service, controller, routes, page, navigation and Dari/Pashto labels. Three `clinic.dental_laboratories.*` permissions are defined; none is synced or granted.

Choices made during the build:

- A country or supplier retired later stays on the laboratory; only a newly chosen one is checked. Restore checks the country.
- Refused forms on these routes return without the typed values, as for suppliers.

## Checks

- `tests/Feature/DentalLaboratoryTest.php`: 9 passed (suppliers tests also passed). `tests/frontend/dental-laboratories.test.tsx`: 5 passed.
- Full screen suite: 667 passed, 1 failed (`master-data-pages`, identity document type translations; failed before this table too).
- Full server suite: 2068 tests, 2064 passed, 4 skipped, 0 failed.
- Pint, PHPStan, lint, tsc and production build passed.
- Browser, on a copy of the development database: create, duplicate refusal, deactivate, archive, restore, Dari right to left; no console errors. It found the name column collapsing in a narrow window; fixed and checked again. The development database was not changed.
- Not run: PostgreSQL. Dari and Pashto need native review.

## Acceptance

Owner, in chat, 27 December 2026: "Accept build".

## Closure

Owner, in chat, 27 December 2026: "Close table 146". Next table: 147 `laboratory_service_catalog`.

Still open, each needing the owner's word: apply the migration to the development database, sync the three permissions, grant them to a role, commit and push.

## Commit

`6fa2a6a` on `fix/privileged-account-email`, pushed on the owner's word.

## Development database

Owner, in chat, 27 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-146-dental-laboratories-20261227-133532.sqlite`, integrity ok.
- Applied only `2026_12_27_140000_create_dental_laboratories_table`: migrations 183 to 184, tables 177 to 178, 3 triggers, no rows. Integrity ok, no foreign key violations. 15 other migrations stay pending.

Owner, in chat, 27 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-permission-sync-20261227-133600.sqlite`, integrity ok. Three `clinic.dental_laboratories.*` permissions added through the app's catalog service (431 to 434). Grants unchanged at 764; no role holds them.

Owner, in chat, 27 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-role-grant-20261227-133625.sqlite`, integrity ok. `clinic_admin` granted the three permissions through the app's matrix service (grants 764 to 767), no revocations.

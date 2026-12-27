# Table 147 `laboratory_service_catalog` | Inspection and approval request | 27 December 2026

R2.4 · S07 Dental laboratory lifecycle · Size M · 2 days · **Mutable**

**Status: closed.**

## Inspection

- **New app:** no migration, model, route, service or page. Table 146 already refuses to archive a laboratory that this table refers to (`DentalLaboratories::CONSUMERS`). No other session is building it.
- **Legacy (`D:\dental\dentalMIS`):** no laboratory service table found by search. Nothing to map.
- **Dependencies:** `clinics` (signed off 5 December), `currencies` (recorded closed) and `dental_laboratories` (closed 27 December).
- **Pattern to follow:** table 146 dental laboratories.

## Proposed columns

The eight `[proposed]` columns on the sheet, plus `deleted_at`.

| Column | Proposed rule |
| --- | --- |
| `id`, `clinic_id`, `laboratory_id` | Fixed after creation; `(clinic_id, laboratory_id)` references the same clinic's laboratory |
| `code` | 1 to 40 of `A-Z 0-9 _ . / -`; unique in the clinic, archived rows included; fixed after creation |
| `name` | Required, up to 180 |
| `default_price` | 0 to 99,999,999,999.9999 |
| `currency_code` | An active currency when chosen |
| `is_active` | Starts as yes |
| `deleted_at` | Archive mark |

Indexes: `(clinic_id, laboratory_id)` and `currency_code`.

## Proposed rules

1. `default_price` is what the laboratory charges the clinic, not what the patient pays.
2. **Rounding follows the currency** means a price with more decimals than the currency allows is refused, never silently rounded. This is how service prices already work.
3. A new service can only be added to an active laboratory. Its services can still be edited after the laboratory is deactivated.
4. A price can be changed; the audit record keeps the old and new price and currency. Later laboratory cases keep their own copy of the price.
5. **Activate** and **Deactivate** are named buttons. Only an inactive service can be archived; restore returns it inactive. No permanent delete.
6. Archive is refused when a later case item uses the service. Translations (a later table) stay with the archived service.

One consequence of table 146: a laboratory that has any service, archived ones included, can be deactivated but not archived.

## Proposed access

`clinic.laboratory_service_catalog.view`, `.create`, `.update`; default deny, no role granted. The clinic-administration check applies, and `update` covers activate, deactivate, archive and restore. Anyone who can view sees prices.

## Screen and tests

- One clinic page: list, form, search by code or name, filters for laboratory, currency and status, sorting, pagination. English, Dari, Pashto, right to left. No exports.
- Tests: audited create and update, another clinic's laboratory and rows refused, duplicate code, currency decimals, state changes, permission denial, database guards. Browser check on a copy.
- PostgreSQL gets constraints and guards in the migration, untested without a disposable database.

## For the owner to decide

Approve the columns with their limits, rules 1 to 6 and the access above.

Approval does not cover a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 27 December 2026: "Approve as recommended".

## Implementation

Migration (with database guards), model, factory, opt-in demo seeder, retention settings, policy, request, service, controller, routes, page, navigation and Dari/Pashto labels. Three `clinic.laboratory_service_catalog.*` permissions are defined; none is synced or granted.

Choices made during the build:

- Restore is refused while the service's currency is inactive. A currency retired later can still be edited on a live service.
- A later case item is expected to refer to a service by `clinic_id` and `laboratory_service_id`; recheck when that table is built.

## Checks

- `tests/Feature/LaboratoryServiceTest.php`: 9 passed (dental laboratory tests also passed). `tests/frontend/laboratory-services.test.tsx`: 6 passed.
- Full screen suite: 673 passed, 1 failed (`master-data-pages`, identity document type translations; failed before this table too).
- Full server suite: 2077 tests, 2073 passed, 4 skipped, 0 failed.
- Pint, PHPStan, lint, tsc and production build passed.
- Browser, on a copy of the development database: create, too many decimals refused, price change, deactivate, archive, restore, Dari right to left; no console errors. The development database was not changed.
- Not run: PostgreSQL. Dari and Pashto need native review.

## Acceptance

Owner, in chat, 27 December 2026: "Accept build".

## Closure

Owner, in chat, 27 December 2026: "Close table 147". Next table: 148 `laboratory_cases`.

Still open, each needing the owner's word: apply the migration to the development database, sync the three permissions, grant them to a role, commit and push.

## Commit

`b15ec30` on `fix/privileged-account-email`, pushed on the owner's word.

## Development database

Owner, in chat, 27 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-147-laboratory-service-catalog-20261227-135911.sqlite`, integrity ok.
- Applied only `2026_12_27_150000_create_laboratory_service_catalog_table`: migrations 184 to 185, tables 178 to 179, 3 triggers, no rows. Integrity ok, no foreign key violations. 15 other migrations stay pending.

Owner, in chat, 27 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-service-permission-sync-20261227-135931.sqlite`, integrity ok. Three `clinic.laboratory_service_catalog.*` permissions added through the app's catalog service (434 to 437). Grants unchanged at 767; no role holds them.

Owner, in chat, 27 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-service-role-grant-20261227-135958.sqlite`, integrity ok. `clinic_admin` granted the three permissions through the app's matrix service (grants 767 to 770), no revocations.

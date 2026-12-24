# Table 099 — branch_addresses closeout

**Date:** 23 December 2026  
**Status:** Implementation and automated evidence complete; final owner acceptance pending. SQLite scope.

## Inspection and dependencies

- No legacy `branch_addresses` table or migration was found in `D:\dental\dentalMIS`. The closest legacy table, `clinic_branches`, contains `id, clinic_id, legal_entity_id, code, name, country_iso2, time_zone, currency_code, primary_locale, status, is_main_branch, opened_on, created_at, updated_at`; it has no address fields.
- Dependency sign-offs are recorded for `administrative_areas` (Table 090, 22 December), `clinic_branches` (Table 029, SQLite acceptance, 7 December), and `clinics` (5 December). These records do not approve PostgreSQL migration or deployment.
- The owner replied “complete it” after the 17-column proposal. This was treated as approval to implement that contract.

## Implemented

- Added a forward-only migration that preserves the earlier migration history, validates existing required area/street data before changing the table, and applies the proposed widths, nullability, composite branch tenant FK, and `(clinic_id, branch_id, administrative_area_id)` index. PostgreSQL timestamp conversion uses UTC, matching `config/app.php`.
- Added `deleted_at` and Eloquent `SoftDeletes` for the requested mutable lifecycle. The active-primary unique index ignores removed rows. Restore rechecks branch access, clinic/branch status, area country/activity, and primary-address conflicts.
- Added clinic branch `view` and `manage` permissions alongside the existing platform permissions. Clinic users need an active membership and the matching role permission on the requested branch. Queries include both clinic and branch IDs.
- Kept audit events free of address values, including primary changes, removal, and restore. Added a branch-aware factory; existing demo seed data supplies the required administrative area and street.
- Updated the React screen with required area/street validation, active/removed/all filtering, remove and restore actions, restore errors, and Dari/Pashto labels. Existing search, filters, sorting, pagination, empty state, and Inertia form processing remain in place.

## Evidence

- `php artisan test --compact tests/Feature/BranchAddressTest.php` — **18 passed, 194 assertions**. The suite asserts an in-memory SQLite connection and covers migration integrity, tenant FK, area-country guards, validation, audit redaction, clinic-user create/update, unassigned-branch denial, search/pagination, soft deletion, and restore conflicts.
- `npx.cmd vitest run tests/frontend/branch-addresses.test.tsx` — **3 passed**, including English LTR, Dari RTL, and Pashto RTL rendering.
- `npm.cmd run types:check` — passed.
- `vendor\bin\pint --test` on the changed PHP files — passed.
- `php artisan route:list --path=clinic` — clinic-scoped list, create, update, delete, and restore routes registered.

## Micro-checkpoints

| Checkpoint | Status | Evidence / reason |
| --- | --- | --- |
| 01 Inspect | Verified | New app artifacts and legacy sources inspected. |
| 02 Approve schema | Approved | Owner direction “complete it” applied to the presented 17-column contract. |
| 03 Migration | Verified | Forward migration runs in the in-memory SQLite suite. |
| 04 Model | Verified | `BranchAddress` relations, casts, `SoftDeletes`, and factory. |
| 05 DB integrity | Verified | Restrictive FKs, composite tenant FK, checks, and indexes covered. |
| 06 Validation | Verified | Request and service validation cover required area/street and branch country. |
| 07 Service | Verified | Transactional create/update/delete/restore and primary handling. |
| 08 Authorization | Verified | Platform permission and per-branch clinic permission paths tested. |
| 09 Audit | Verified | Changes audited without address content. |
| 10 HTTP | Verified | Scoped routes and cross-branch denial covered. |
| 11 Listing | Verified | Branch-scoped results and empty state. |
| 12 Search | Verified | Search test passed. |
| 13 Sorting | Verified | Sort input is allowlisted and tested. |
| 14 Filtering | Verified | Type, primary, area, and lifecycle filters tested. |
| 15 Pagination | Verified | Multi-page results tested. |
| 16 React UI | Verified | Localized component test covers LTR/RTL and actions. |
| 17 Create | Verified | Platform and authorized clinic-user create paths passed. |
| 18 Update | Verified | Update succeeds and audits. |
| 19 Delete / restore | Verified | Soft delete and conflict-safe restore passed. |
| 20 Localization | Verified | English, Dari, and Pashto component rendering passed. |
| 21 Exports | N/A | No branch-address export is requested or exposed by this table scope. |
| 22 Automated tests | Verified | Feature, frontend, type, and formatter checks passed. |
| 23 Acceptance tests | Partial | Automated acceptance evidence passed; no interactive browser session was run. |
| 24 Close | Awaiting owner | Final owner acceptance is outstanding. |

## Deployment note

The forward migration intentionally stops if an existing row has a null/blank administrative area or street. Review and repair any such records before applying it to a persistent database. No persistent migration or deployment was run. PostgreSQL execution was not run.

**Owner/date:** Pending.

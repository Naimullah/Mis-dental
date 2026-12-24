# 101 `branch_licenses` — implementation and close review

**Date:** 23 December 2026  
**Status:** Implementation and automated SQLite evidence complete; final owner close acceptance pending.

## Inspection and approval

- No matching `branch_licenses` table, migration, model, or schema was found in `D:\dental\dentalMIS`.
- Dependencies `clinics`, `clinic_branches`, and `license_types` were accepted for this work. `clinic_branches` has an SQLite owner acceptance dated 7 December 2026. `clinics` has an earlier SQLite acceptance. `license_types` is documented in `P01-module-review.md` as awaiting owner approval; the owner’s 23 December reply “approval” was treated as confirming this dependency and approving the proposed schema and lifecycle.
- The 23 December owner reply approved the 11 proposed fields, the tenant composite FK and `(clinic_id, branch_id, license_type_id)` index, and mutable soft deletion.
- The original table migration is already recorded as applied. Added forward migration `2026_12_23_000000_align_branch_license_contract_and_soft_deletes`; no persistent database migration was run during this work.

## Implemented

- Narrowed `license_number` to 40 characters, set the verification field to 40, made `document_storage_key` required at 500, converted PostgreSQL timestamps to `TIMESTAMPTZ`, added `deleted_at`, and changed duplicate identity to a partial unique index for active rows.
- Preserved the `clinic_id`/`branch_id` composite FK, license jurisdiction and facility checks, identity guards, and hard-delete rejection. Existing null document keys receive private generated keys during upgrade. A migration stops if existing license numbers exceed 40 characters rather than truncating them.
- Added `BranchLicenseFactory`, soft-delete/restore service actions with conflict validation and audit events, and clinic-user permissions scoped to assigned branches. Platform permissions remain separately gated. `document_storage_key` is generated privately, hidden from responses, and excluded from audits.
- Added remove/restore controls and active/removed filtering to the React page, with English, Dari, and Pashto strings. Clinic branch management shows the license link only to users with the branch-scoped view permission.

## Evidence

- `php artisan test --compact tests/Feature/BranchLicenseTest.php tests/Feature/BranchLicenseRulesTest.php tests/Feature/ClinicManagementSelfServiceTest.php` — **11 passed, 294 assertions**. This uses in-memory SQLite and exercised the old-to-new migration, tenant FK and jurisdiction guards, clinic-user branch denial and allowed access, create/update/verification audit, audit redaction, remove/restore, and filters.
- `npx.cmd vitest run tests/frontend/branch-licenses.test.tsx` — **3 passed**, including Dari and Pashto RTL rendering.
- `npm.cmd run types:check` — passed.
- `vendor\bin\pint --test` — passed after applying the three reported import-order fixes.
- `php artisan route:list --path=licenses` — platform and clinic-scoped list, create, update, verify, remove, and restore routes registered.
- PostgreSQL execution and browser acceptance were not run. The dependency acceptance and migration evidence are SQLite-only.

## Micro-checkpoints

| Checkpoint | Status | Evidence / reason |
| --- | --- | --- |
| 01 Inspect | Verified | New app artifacts and legacy search recorded above. |
| 02 Approve schema | Approved | Owner reply “approval”, 23 December 2026. |
| 03 Migration | Verified | Forward migration runs in the in-memory SQLite feature suite. |
| 04 Model | Verified | `BranchLicense` relations, enum cast, hidden storage key, and `SoftDeletes`. |
| 05 DB integrity | Verified | Composite tenant FK, checks, unique active identity, jurisdiction trigger, and hard-delete guard. |
| 06 Validation | Verified | Required field validation and 40-character license number bound. |
| 07 Service | Verified | Transactional create/update/decision/remove/restore and restore conflict validation. |
| 08 Authorization | Verified | Platform gates and clinic-user per-branch membership permissions tested. |
| 09 Audit | Verified | Create/update/decision/remove/restore recorded; storage key and license value absent from audit output. |
| 10 HTTP | Verified | Scoped platform and clinic routes; cross-tenant and branch denial tested. |
| 11 Listing | Verified | Clinic/branch scoped listing and empty state. |
| 12 Search | Verified | License number and issuing authority search. |
| 13 Sorting | Verified | Allowlisted sort inputs and ordering. |
| 14 Filtering | Verified | Type, verification, expiry, and active/removed filters. |
| 15 Pagination | Verified | Existing page size and paginator behavior covered. |
| 16 React UI | Verified | List, form, actions, validation, and RTL render tests. |
| 17 Create | Verified | Valid create succeeds and is audited. |
| 18 Update | Verified | Valid update succeeds and is audited. |
| 19 Delete / restore | Verified | Soft delete and conflict-checked restore succeed and are audited. |
| 20 Localization | Verified | English, Dari, and Pashto labels; RTL render tests pass. |
| 21 Exports | N/A | No export is specified for this table or screen. |
| 22 Automated tests | Verified | Feature, frontend, type, and formatting checks listed above. |
| 23 Acceptance tests | Verified | Automated tenant, branch authorization, lifecycle, audit, and localization acceptance assertions pass; browser run remains unperformed. |
| 24 Close | Pending | Awaiting final owner acceptance of the implementation and SQLite evidence. |

**Evidence / blockers:** PostgreSQL execution and browser acceptance remain unverified; no persistent migration was applied.  
**Owner/date:** schema approval recorded 23 December 2026; final close acceptance pending.

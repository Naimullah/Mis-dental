# 121 inventory_categories | Inspection, approval and implementation evidence | 24 December 2026

R2.2 | T08 Inventory masters, suppliers & reorder rules | Size S (1 working day, 200) | Mutable lifecycle. No persistent database migration or permission grant was run.

## Inspection

- **New app:** No `inventory_categories` migration, model, route, service, controller, or page existed before implementation. Nothing was partly done, so no existing module was rebuilt.
- **Legacy app (`D:\dental\dentalMIS`):** No matching inventory-category table or equivalent was found in the legacy migration/schema sources or in `database.sqlite` and `p03_dev.sqlite`. There are no matching legacy fields to list or map.
- **Dependency:** `clinics` has owner SQLite sign-off recorded in [P05-module-review.md](../../P05-module-review.md#L345). That sign-off did not include PostgreSQL or persistent database writes.

## Approval recorded

On 24 December 2026, the owner replied **“approval”** to the proposal for the five requested columns, nullable `deleted_at`/SoftDeletes, clinic-leading tenant keys and unique code, and the five local/testing seed values: Consumables, Instruments, Equipment, Laboratory materials, and Protective equipment.

## Implemented

- Additive `inventory_categories` migration: required identity `id`, required `clinic_id`, required `code`, required `name`, required `is_active`, plus nullable `deleted_at`. It adds unique `(clinic_id, code)` and `UNIQUE (clinic_id, id)` for later tenant-safe item links. SQLite and PostgreSQL DDL branches are present; immutable clinic/id and no-hard-delete guards protect history.
- `InventoryCategory` with SoftDeletes, factory, idempotent local/testing seeder, validated request, default-deny clinic policy, and clinic-scoped transaction service.
- Signed audit events for create/update/activation/archive/restore. Archived category codes stay reserved; restore checks clinic scope and code conflicts.
- Clinic routes and permissions for view/create/update, with scoped list, search, status filtering, sorting and pagination.
- React form/list with loading, empty, validation and access-denied states; Dari/Pashto labels and RTL direction handling; sidebar entry.

## Verification

- `InventoryCategoryTest`: **7 tests, 115 assertions passed** on in-memory SQLite. Covers create/update audit, duplicate code rejection (including archived code retention), cross-clinic read/write rejection, default-deny access, search/filter/sort/pagination, SQLite schema guards, archive/restore and idempotent seeding.
- Frontend RTL tests: **2 passed**, one each for Dari and Pashto.
- TypeScript check: **passed**.
- PHPStan on the new backend files: **passed, 0 errors**.
- Production frontend build: **passed** (2449 modules transformed).
- No persistent database was changed.

## Owner acceptance and close

On 24 December 2026, the owner replied **“Accept 23 and sign off 24”**. Checkpoint 23 is accepted and checkpoint 24 is signed off. Table 121 `inventory_categories` is closed.

Carried forward: no real-browser walkthrough or native review of Dari/Pashto wording was done; no permission role grants were made, so access remains denied until an authorized role receives the new permission codes. Stop before table 122.

## Micro-checkpoint tracker

Checkpoints 01–20 and 22–23 are accepted on the evidence above. Checkpoint 21 is N/A because no export is defined. Checkpoint 24 is signed off.

**Evidence / carried forward:** SQLite and code checks recorded above; role grant and browser/native-language review remain open.

**Owner/date:** schema approval and “Accept 23 and sign off 24” received 24 December 2026; table closed.

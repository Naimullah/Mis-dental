# Table 125: stock locations

## Inspection and approval

- No stock location migration, model, route, service, or page existed in the new app before implementation.
- No matching legacy table definition was located under `D:\dental\dentalMIS` or in the legacy SQLite database files inspected. Legacy field parity remains unverified.
- `clinics` and `clinic_branches` are already implemented. Their prior branch acceptance is recorded in the existing review trail; PostgreSQL/final branch acceptance was still outstanding at inspection.
- Owner approval received in this session for the proposed columns, active/inactive states and transitions, branch scoping, archive/restore behavior, and local/testing seed convention.

## Implemented additive changes

- Added `stock_locations` with identity primary key, clinic and branch references, immutable tenant/branch/code identity, clinic/code uniqueness, `(clinic_id, branch_id)` index, status check, and soft deletion.
- Added branch nested routes and default-deny view/create/update permission checks against effective membership for that exact branch.
- Added validated create/update operations, named activate/deactivate actions, inactive-only archive, conflict-safe restore, and transactional signed audit records.
- Added a searchable, sortable, paginated React screen, sidebar entry, English/Dari/Pashto labels and RTL direction handling.
- Added an idempotent local/testing demo seeder, a model factory, and focused backend/frontend checks.

## Verification

- `php artisan test tests/Feature/StockLocationTest.php`: 3 tests passed, 34 assertions. This ran migrations using the configured in-memory SQLite database.
- `npx.cmd vp test run tests/frontend/stock-locations.test.tsx`: 2 RTL locale tests passed.
- `npm.cmd run types:check`: passed.
- PostgreSQL execution and browser/native device RTL review were not run in this environment.

## Acceptance status

- Checkpoints 01–22: evidence is in the implementation and tests; individual owner checkpoint acceptance was not recorded.
- Checkpoint 23: accepted by owner after automated checks passed.
- Checkpoint 24: signed off by owner on 2026-12-24.
- No export is defined for this table; checkpoint 21 is not applicable (no export requirement specified).

## Applied to the dev database (24 December 2026)

The owner approved applying tables 125 and 127 together ("Apply both"), because 127 has a foreign key to `stock_locations`.

- Backup: `database/database.sqlite.before-tables-125-127-20261224_052019` (time in UTC), SHA-256 `80d91cff71305aa4c9fbcd3eb900151e000fd6f7a10d23795da14edaa78d4a58`; integrity ok, no foreign key errors.
- Applied only `2026_12_24_110000_create_stock_locations_table` and `2026_12_24_130000_create_inventory_reorder_policies_table` (batch 30). Table 126 (suppliers) stays pending.
- No permission change was pending, and none was granted by this step.
- After: integrity ok, no foreign key errors, both tables and their guards present and empty. No other row count changed apart from `migrations` (+2).

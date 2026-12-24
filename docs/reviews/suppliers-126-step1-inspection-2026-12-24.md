# Table 126 suppliers | R2.2 T08 | 24 December 2026

## Inspection and approval

The initial scan found no supplier migration, model, route, service, controller, permission, page or SQLite table in the current app. Existing clinic administration, inventory, authorization, audit and localization infrastructure could be reused.

No supplier or vendor equivalent was found in the legacy source and schema files under `D:\dental\dentalMIS`, or in the SQLite catalogs for `database.sqlite`, `p03_dev.sqlite` and its four backups. No legacy field list could be verified.

[Clinics](../../P05-module-review.md#L345) received owner sign-off on 5 December. [Countries](Dental-MIS-v5.1-CRUD-countries.md#L77) recorded 23/23 for SQLite on 6 December. These approvals cover SQLite. PostgreSQL acceptance remains separate.

The owner wrote **“Approved as proposed”** on 24 December 2026 in response to the inspection, nine columns, soft deletion, constraints, state transitions and implementation plan. This approval covers checkpoints 01 and 02.

## Implementation and review

- [Migration](../../database/migrations/inventory/2026_12_24_120000_create_suppliers_table.php) adds identity id, clinic_id, supplier_code, legal_name, contact_name, nullable phone_e164 and email, country_code, status and nullable deleted_at. It includes both foreign keys, the clinic/country index, clinic/code and clinic/id uniqueness, status and archive checks, immutable identity and hard-delete protection. SQLite uses INTEGER PRIMARY KEY AUTOINCREMENT.
- [Service](../../app/Services/Inventory/Suppliers.php) and [policy](../../app/Policies/SupplierPolicy.php) require active clinic administration and view plus the relevant create or update permission. Only update-authorized administrators receive stored phone and email values. Signed events omit both fields, including on contact-only edits. Validation redirects omit request values. Supplier payables are left to future accounting data.
- New rows start active. Block and deactivate move active suppliers to blocked and inactive respectively. Only unblock returns blocked suppliers to active. Only activate returns inactive suppliers to active. Archive requires inactive status. Restore checks clinic, reserved code and active country and keeps the supplier inactive.
- [Retention settings](../../config/suppliers.php) accept held supplier IDs and per-clinic protected codes. Both lists start empty. The dependency check expects clinic_id and supplier_id on expenses, dental_laboratories, purchase_orders, goods_receipts and supplier_invoices as each table becomes available. The dependency test uses a disposable purchase_orders fixture. Recheck these keys when each consumer is implemented.
- The [React page](../../resources/js/pages/clinic/suppliers/index.tsx) at `/clinic/{clinic}/suppliers` supports validation, search by code or name, status filtering, sorting, 25-row pagination, loading and empty states. Permission denial uses the shared translated 403 page. The shared pagination type now describes optional Laravel links, resolving the stock locations type error.
- The [demo seeder](../../database/seeders/Inventory/SupplierSeeder.php) runs only in local/testing environments with active clinics and an active AF country. No persistent migrations, permission sync, role grants or seeding were performed.

## Verification

| Check | Result |
| --- | --- |
| [Supplier feature tests](../../tests/Feature/SupplierTest.php) on in-memory SQLite after the final clinic write predicate | 9 passed, 229 assertions |
| Combined supplier, inventory item and stock location backend regression before the final predicate | 21 passed, 456 assertions, including the supplier tests |
| [Supplier component tests](../../tests/frontend/suppliers.test.tsx) plus inventory items and stock locations | 13 passed across three files, including 6 supplier cases |
| Headless Edge at 1440 and 390 CSS pixels | List and edit dialog passed in English, Dari and Pashto with fictional Inertia data. No page overflow or browser errors observed. This was an isolated component check. Authenticated browser writes remain unverified. |
| TypeScript, focused frontend lint, Pint on the new PHP files and git diff whitespace review | Passed |

Review the desktop screenshots in [English](suppliers-126-en.png), [Dari](suppliers-126-fa-AF.png) and [Pashto](suppliers-126-ps-AF.png). Phone and email are fictional. PostgreSQL was not run.

## Owner checkpoints

On 24 December 2026 the project owner wrote **“I sign off table 126”**. All 23 applicable checkpoints are accepted within the verified scope above. Checkpoint 21 is N/A.

- [x] 01 Inspect
- [x] 02 Approve schema
- [x] 03 Migration
- [x] 04 Model
- [x] 05 DB integrity
- [x] 06 Validation
- [x] 07 Service
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP
- [x] 11 Listing
- [x] 12 Search
- [x] 13 Sorting
- [x] 14 Filtering
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- [x] 19 Delete / restore
- [x] 20 Localization
- 21 Exports — N/A under the approved scope because the supplier specification requests no export.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

**Table 126 is closed.** Table 127 has not started.

## Development database apply

On 24 December 2026, at the owner's request, only `2026_12_24_120000_create_suppliers_table` was applied to the local development database (batch 31), after a rehearsal (migrate, rollback, migrate) on a copy.

- Backup: `database/database.sqlite.before-suppliers-126-20261224_073020`, SHA-256 `6a8ed6f89c9235c590cd4ec6496bcbd879f8ac896aaf25d3915ae089fcb6e7e2`.
- After apply: integrity ok, no foreign key errors, `suppliers` empty, no other row counts changed except `migrations`.
- No permission or role changes. `clinic_admin` and `clinic_sub_admin` already held the three supplier permissions.
- The screen was not opened against this database.

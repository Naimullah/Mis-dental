# 107 employee_salary_structures | Inspection and approval request | 23 December 2026

R2.1 / T05 · Human resources, dentists and branch assignments · **Open, implementation approved**

## Inspection

- The new app has no salary structure migration, model, route, service, React page, factory, seeder, dedicated permission or test. Existing [employee management](../../app/Services/Clinics/Employees.php) and [employee screens](../../resources/js/pages/platform/tenants/clinics/employees/index.tsx) use platform access. Salary data must stay within the signed-in clinic.
- No matching legacy table or fields were found in `D:\dental\dentalMIS`. Searches covered source, migrations, reference files and documentation. Read-only schema checks of `database.sqlite`, `p03_dev.sqlite` and its four SQLite backups found no salary or payroll table or corresponding amount columns. The legacy `database/seeders/RbacSeeder.php` line 213 defines `hr.salary_structure.manage`. The P03.01 permission inventory describes it as navigation only. No live legacy database was queried.
- In `D:\dental\claude-base-document`, the v5.1 Development Tracker row 108 lists table 107 as not started. The v5.1 data dictionary identifies it as T05.06. The Columns sheet rows 486–494 mark all nine definitions proposed and flag base_salary as sensitive. No downstream table dependency is listed.

### Prerequisite owner decisions

| Table | Recorded SQLite acceptance | Relevant key |
| --- | --- | --- |
| clinics | [5 December 2026](../../P05-module-review.md#L345) | id |
| currencies | [7 December 2026](currencies-locales-sqlite-acceptance-2026-12-07.md) | code, with minor_units and is_active |
| employees | [7 December 2026, table 38 in the later 34–40 acceptance](Dental-MIS-v5.1-CRUD-inspection.md#L1183) | [UNIQUE (clinic_id, id)](../../database/migrations/staff/2026_11_30_220000_create_employees_table.php) |
| users | [5 December 2026](../../P03-module-review.md#L1187) | id |

The prior employee sign-off permits certain platform readers to see employee names. It does not grant salary access. These records establish SQLite acceptance only.

### Baseline evidence

On 23 December, EmployeeTest, HrFormLabelsTest and CurrencyFallbackTest passed on in-memory SQLite (7 tests, 198 assertions). The existing employees.test.tsx passed 3 Vitest tests. These are dependency checks. Table 107 has no implementation or test results yet.

## Nine definitions submitted for confirmation

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER primary key equivalent |
| clinic_id | BIGINT | Yes | FK to clinics.id, derived from authorized clinic |
| employee_id | BIGINT | Yes | (clinic_id, employee_id) references employees(clinic_id, id) |
| base_salary | NUMERIC(19,4) | Yes | Sensitive |
| fixed_allowance | NUMERIC(19,4) | Yes | Same currency as base salary |
| currency_code | CHAR(3) | Yes | FK to currencies.code |
| effective_from | DATE | Yes | Inclusive |
| effective_to | DATE | No | Inclusive, null for open-ended |
| approved_by | BIGINT | No | FK to users.id |

## Recommended additive changes and behavior

1. Create the table in a new staff migration. Add only nullable `deleted_at` for SoftDeletes beyond the nine fields. Keep ID, clinic and employee immutable. Use restrictive foreign keys, a composite clinic/employee/date index and indexes for employee_id, currency_code and approved_by. The leading clinic_id covers clinic lookups. Add a model, factory and synthetic demo seed.
2. Reject negative amounts. Permit zero for either amount. Round each decimal half-up to the active currency’s minor units (0–4), then store at four places. Follow the [existing decimal calculation](../../app/Services/Finance/PaymentAllocationService.php#L115). Reject unsupported precision or overflow. Verify exact precision on PostgreSQL because SQLite numeric affinity is not equivalent to PostgreSQL NUMERIC.
3. Require end on or after start. Any unarchived period for the same clinic and employee reserves its dates, including pending and open-ended periods across currencies. A shared boundary day overlaps. The day after an end date is available. Recheck on create, update and restore, excluding the current row. Lock the employee in a transaction and enforce the rule in the database with SQLite triggers and a PostgreSQL non-overlap constraint or equivalent concurrency-safe guard.
4. Require active, authorized clinic administrator membership and explicit view, create and update permissions. Require a separate sensitive permission for both amounts, including writes. Omit amounts from unauthorized responses, logs, audit payloads, exception diagnostics and flashed input. Keep search, filters and sort fields free of pay values. Record signed audit events in the same transaction with actor, clinic, record ID and action.
5. Keep approved_by null until an explicit, separately authorized approval by the signed-in clinic administrator. Reject client-supplied approver IDs. Clear approval on material edits and restore. Require separate archive and restore permissions, check dependencies, retention and protected records, preserve history and forbid hard deletion.
6. Build a clinic-scoped React list and form with employee name or number search, dates, currency filters, sorting, pagination, English, Dari and Pashto, RTL checks, validation, loading, empty and denied states. Propose checkpoint 21 as N/A because no export was requested.
7. Test audited changes, rollback, salary redaction, default denial, forged links and cross-clinic access, interval boundaries, concurrent writes, restoration conflicts and rounding. Review the scoped diff and return the evidence for owner acceptance.

## Required decisions and blocker

The owner replied **“Approve as recommended”** on 23 December 2026, accepting the inspection, nine definitions, lifecycle and behavior. The owner separately replied **“Approve isolated disposable PostgreSQL testing”** on 23 December 2026 for a temporary local cluster with synthetic data only. **Table 107 must remain open until the PostgreSQL rule test passes and the owner signs off.**

## Checkpoints

Checkpoints 01 and 02 accepted on 23 December 2026. Other applicable checkpoints await owner acceptance.

- [x] 01 Inspect
- [x] 02 Approve schema
- [ ] 03 Migration
- [ ] 04 Model
- [ ] 05 DB integrity
- [ ] 06 Validation
- [ ] 07 Service
- [ ] 08 Authorization
- [ ] 09 Audit
- [ ] 10 HTTP
- [ ] 11 Listing
- [ ] 12 Search
- [ ] 13 Sorting
- [ ] 14 Filtering
- [ ] 15 Pagination
- [ ] 16 React UI
- [ ] 17 Create
- [ ] 18 Update
- [ ] 19 Delete / restore
- [ ] 20 Localization
- 21 Exports — N/A by owner approval because no export was requested.
- [ ] 22 Automated tests
- [ ] 23 Acceptance tests
- [ ] 24 Close


## Takeover, evidence and results | 23 December 2026

The owner told this session **"take over 107"**. The build above was found complete on disk (written about 09:19 to 09:28) and no listed session was running. This session reviewed it, ran it, added a sort and pagination test and fixed three type findings in the PostgreSQL test. No application code, migration or behavior was changed.

**PostgreSQL rule test: passed** (1 test, 26 assertions) on PostgreSQL 16.16, a throwaway cluster on 127.0.0.1 with synthetic data (binaries: npm `@embedded-postgres/windows-x64` 16.16.0-beta.19, checksum equal to the registry's). It covers exact 19,4 amounts, clinic and employee keys, date order, the overlap constraint, a two-connection race, no delete and fixed identity. The server was stopped afterwards; its folder remains in the user's temp directory (`salary107-pg-c7z13q300`) and can be deleted.

**Other checks:** SQLite `EmployeeSalaryStructureTest` 7 pass; page test 6 pass; 42 labels present in Dari and Pashto; Pint clean; PHPStan clean on the table's files (two older findings remain in `StaffSeeder` lines 83 and 88, not in the salary lines); Vitest 514 of 515 (table 094's known case); `tsc` clean; build passes. Full PHP suite 1786 tests: 1689 passed, 87 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures, and 1 `TreatmentPlanItemDemoSeederTest` failure that passes on rerun.

**Development database:** unchanged; the table is not there. On a copy, the migration and permission sync ran cleanly (table, 4 triggers, 7 permissions, integrity ok). Until it is migrated, anything that reads the table there (and `StaffSeeder`) will fail.

**Not done:** no browser check; native Dari and Pashto review; the new permissions are not granted to any role (grants go to the clinic administrator role and need the sensitive permission for any amount).

Proposed for acceptance: 03–20, 22, 23. N/A: 21 (approved earlier). 24 waits for the owner's sign-off; the PostgreSQL condition is now met.


## Acceptance and development database migration | 23 December 2026

The owner replied **"Accept and migrate"**: checkpoints 03–20, 22 and 23 accepted on the evidence above (21 N/A), and the migration and permission sync approved for the real development database.

- Backup first: `database/backups/database-before-107-salary-structures-20261223-095715.sqlite` (integrity ok).
- Only the 107 migration was run (`--path`); 21 other migrations remain pending.
- `permissions:sync --apply`: permissions 330 to 337 (the seven salary permissions); role grants (509) and user roles (5) unchanged.
- Checked: table and 4 triggers present, no rows (no seeder run), integrity ok. Not opened in a browser.

24 (close) is left for the owner's word. The PostgreSQL condition is met.

The owner replied **"Close 107"**: checkpoint 24 accepted. Table 107 `employee_salary_structures` is closed. This supersedes the "Open" status line and the unticked checkpoint list above: 01–20, 22, 23 and 24 are accepted, 21 is N/A.

Carried forward: no browser check; Dari and Pashto strings need native review; no role has the salary permissions. Tables 107 and 108 are now both closed; next on the sheet is 109 `specialties`.

# 090 administrative_areas | 22 December 2026

R2.1 | P01 Global countries, currencies, locale & jurisdiction catalog | Mutable

**Closed by owner on 22 December 2026.**

## Inspection and written approval

- The [original migration](../../database/migrations/reference-data/2026_11_22_000006_create_administrative_areas_table.php) already defines the seven columns, country foreign key, same-country parent key, country/parent and country/level indexes, and per-country code uniqueness. The development SQLite catalog had 34 areas with no case-insensitive code collisions.
- The model, request, service, [routes](../../routes/administrative-areas.php), React page, form, exports and 34-province seeder exist. Gaps included the broad master-data gate, missing factory and archive workflow, case-sensitive codes and missing audit change details.
- Legacy D:\dental\dentalMIS has migration 2026_10_24_071508_create_administrative_areas_table.php and an empty table in database/p03_dev.sqlite. Fields are id, country_code, parent_id, level_code, area_code, canonical_name and is_active. The other legacy database.sqlite had no match.
- [Countries](Dental-MIS-v5.1-CRUD-countries.md#L89) received 23/23 SQLite acceptance on 6 December 2026. PostgreSQL final acceptance remains open.
- On 22 December the owner replied “approve” to the proposed additive design. Retain the hierarchy and seed data, add soft deletion, protect the seeded AF codes, reserve codes case-insensitively per country and check dependencies before archival. Restore inactive after revalidation. Introduce six default-deny platform permissions, preserve owner access, require update for the existing translation action, record signed changes and verify the multilingual UI and exports. Use isolated SQLite.

## Implementation and review

- The [follow-up migration](../../database/migrations/reference-data/2026_12_22_190000_protect_administrative_areas.php) adds deleted_at and a per-country unique index over uppercase codes. It preserves rows, IDs, existing indexes and foreign keys. SQLite guards enforce field values, immutable country and ID, protected codes, hierarchy and retention. Populated archives block rollback. The original migration and 091 schema remain unchanged.
- The [model](../../app/Models/AdministrativeAreas/AdministrativeArea.php) uses SoftDeletes and HasFactory. The [factory](../../database/factories/AdministrativeAreas/AdministrativeAreaFactory.php) accepts an existing country. The [seeder](../../database/seeders/Reference/AdministrativeAreaSeeder.php) looks up existing codes before inserting missing provinces. Replaying it twice produced the same 34 areas.
- The [service](../../app/Services/AdministrativeAreas/AdministrativeAreaService.php) authorizes changes, locks the country, enforces the six-level limit, parent country and activation rules, and signs the action and individual changes in the write transaction. Input codes are trimmed and uppercased. Case-insensitive conflicts include legacy lowercase codes and archived rows.
- Archive requires an inactive, unprotected area. Child areas, translations including retained history, holidays and clinic, branch or patient addresses prevent archival. The holiday validator excludes archived areas. Restore checks permission, active country, hierarchy and code and leaves the area inactive. There is no hard-delete route.
- The [policy](../../app/Policies/AdministrativeAreaPolicy.php) uses platform.administrative_areas.view plus the relevant create, update, archive, restore or export grant. Active platform owners retain access. The master-data switch grants no area access. Update covers status and the existing translations endpoint. No new role grants or permission sync ran against a persistent database.
- The [page](../../resources/js/pages/platform/master-data/administrative-areas/index.tsx) shows permitted actions, a separate archived filter, sorting, search, hierarchy, pagination, status and lifecycle confirmations. The form handles parent lookup failures and protected codes. Unauthorized browser requests use the translated 403 page. PDF and XLSX require view and export.
- Reviewed the area changes and the targeted edits to shared permissions, navigation, validation, language files and tests. The branch-address regression test now loads its existing migration from migrations/clinics. Other pre-existing work was left in place.

## Verification on 22 December 2026

- PHPUnit passed 94 tests with 1,337 assertions on in-memory SQLite. The run covered the area schema, service, HTTP and [lifecycle](../../tests/Feature/AdministrativeAreaLifecycleTest.php), master data audit, permission catalog, public holidays, branch and clinic addresses, and patient registry.
- Acceptance cases included delegated create and update with verified signatures and before/after values, no duplicate update audit, rollback on audit failure, denied access with open access enabled, scope, hierarchy and conflicts, reserved codes, repeat seeding, archive, inactive restore, migration replay with existing data, sorting and pagination, PDF and Excel.
- Vitest passed 47 tests across [area interactions](../../tests/frontend/administrative-areas.test.tsx), master-data pages and sidebar. The tests exercise translated validation, denial, empty and loading states and both lifecycle confirmations. A key check found all 81 sampled messages in each of the Dari and Pashto dictionaries.
- Headless Edge rendered the actual React list and opened the create and edit dialogs with isolated synthetic Inertia props. English LTR and Dari RTL passed at 1,250 px and Pashto RTL at 504 px. Checks included code fields in LTR and no horizontal page or dialog overflow. The browser check did not submit to a live server. HTTP tests covered writes.
- PHPStan and Pint passed on the 16 targeted PHP files. TypeScript, targeted frontend lint and Git whitespace checks passed.
- The checks did not include PostgreSQL, a production deployment, a native-language review or the full unrelated project suite. The new SQLite triggers are specific to SQLite. No persistent database migration, seeding or role assignment was performed.

## Checkpoints

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (archive and inactive restore) | [x] 20 Localization

[x] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

All 24 checkpoints apply and are accepted.

## Owner sign-off | 22 December 2026

The owner accepted the evidence for 03–24 and wrote “Accept the evidence and close 090. Stop before 091.”

Table 090 is closed on the SQLite evidence above. Work stopped before table 091, administrative_area_translations.

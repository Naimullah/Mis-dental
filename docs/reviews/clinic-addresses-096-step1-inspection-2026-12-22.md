# 096 clinic_addresses | Step 1 inspection and Step 2 proposal | 22 December 2026

Sheet for 096 was not pasted in full; this follows the same 7-step, 24-checkpoint pattern as 092/093, picked up after the owner chose this table over 095 (095 is under active, uncommitted work in another session; see the hand-over note in the shared folder).

## Step 1 findings

**Legacy table:** no `clinic_addresses` or `branch_addresses` migration, model or schema file was found in `D:\dental\dentalMIS` (its own migrations, models and schema docs were searched). This table has no legacy equivalent; it is new to this project.

**What already exists here**, committed on `main` (commit `5f1b52b`, "66 table"), not built by this session:
- Migration `database/migrations/clinics/2026_11_29_050000_create_clinic_addresses_table.php`: raw SQL table with its own checks (locality and street length, lat/lon range and pairing, address type in `head_office`/`correspondence`), a composite FK tying the area to the same country as the address, a unique index of one address per type per clinic, and triggers (SQLite) / a function and trigger (PostgreSQL) that block both delete and any change to `id`, `clinic_id` or `created_at`. The design is deliberate: addresses are edited in place and never deleted or moved to another clinic — the sheet's lifecycle line proposing `deleted_at`/`SoftDeletes` does not apply here, and the migration's own comment states why.
- Model `App\Models\Clinics\ClinicAddress`: casts, a `clinic()` and `administrativeArea()` relation, and model-level guards (`updating`/`deleting`) that mirror the database triggers so the same rule fails before a query is even sent.
- Enum `App\Enums\ClinicAddressType` (`head_office`, `correspondence`), with labels.
- Permissions `platform.clinic_addresses.view` and `.manage` (both High sensitivity), already in `config/permissions.php` and `Permission.php`.
- Service `App\Services\Clinics\ClinicAddressService::save()`: authorizes via `Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_ADDRESSES)`, runs in a transaction, locks the clinic and the address row, refuses a write on a closed clinic, checks the area is active and in the same country, enforces one address per type, and audits `clinic.address_created`/`clinic.address_updated` without the address text.
- Controller, form request (`SaveClinicAddressRequest`) and routes (`routes/clinics.php`): index, an `areas` lookup scoped to active areas of one country, `store` and `update`; there is no delete route (a direct `DELETE` returns 405, tested).
- React page `resources/js/pages/platform/tenants/clinic-addresses/index.tsx`: listing, search, country/type/clinic filters, sorting, pagination, create/edit form, `canManage` gating. All 29 of its translation keys exist in both `lang/fa-AF.json` and `lang/ps-AF.json` — checked by script, none missing.
- Tests `tests/Feature/ClinicAddressTest.php` (6 tests, 152 assertions, all passing): database constraints (duplicate type, cross-country area, inactive area, bad coordinates, delete/move/identity-change all rejected), model guards, create/edit validation and audit, one-address-per-type, a closed clinic frozen, listing/search/filter/sort and the no-delete route, and the area lookup scoped to active areas.

**Gaps found, all cosmetic (no behavior change):**
- No dedicated `ClinicAddressPolicy` class; the service calls `Gate::forUser(...)->authorize(...)` directly. Functionally equivalent to the policy-class pattern used for 092/093, just written differently.
- PHPStan (not run repo-wide; just these files) reports 15 findings, all missing-type-hint or redundant-code style issues, no logic bugs:
  - `SaveClinicAddressRequest::rules()`, `ClinicAddressQuery::filters()` and `::paginate()`, `ClinicAddressService::save()` — array/generic value types not spelled out.
  - `ClinicAddress::clinic()` / `administrativeArea()` — `BelongsTo` generics not spelled out.
  - `ClinicAddress->created_at` flagged as undefined because the model turns off `$timestamps` and sets the cast by hand; a `@property` doc tag would clear this without changing behavior.
  - Two `Model::$id` accesses in the service (through `$clinic->addresses()->make()`/`lockForUpdate()->findOrFail()`) are typed as the base `Model`, not `ClinicAddress`; PHPStan cannot see the relation's return type.
  - One `?->value ?? ` that PHPStan says is redundant (the left side is never null there).
  - `AdministrativeArea::country_code` / `::is_active` flagged after `AdministrativeArea::query()->find($areaId)`, whose return type PHPStan can't narrow past `Model|Collection|null`.
- `exports` (checkpoint 21): there is no export route for this table. Given the lifecycle note above and that this is an internal clinic record rather than a reference catalog, exports look like a reasonable **N/A** here, but that is the owner's call, not mine.

**Dependencies:** `clinics` and `clinic_legal_entities` are long-standing core tables, already in use throughout the app; `administrative_areas` is table 091, whose protective migration (`2026_12_22_190000_protect_administrative_areas`) is written and tested but still pending on the real development database (noted already for table 093). None of that affects `clinic_addresses` on the in-memory test database, where everything above passes; it does mean the real development database is one migration away from matching what these files assume.

## Step 2 proposal

Nothing here needs a schema or behavior change. Proposed, for approval before touching anything:
1. Add PHPDoc array/generic shapes to `SaveClinicAddressRequest::rules()`, `ClinicAddressQuery::filters()`/`::paginate()` and `ClinicAddressService::save()` (typing only).
2. Add `@property-read` doc tags to `ClinicAddress` for `created_at` (and the relation return generics), and type-hint the two `addresses()->...` calls in the service so they return `ClinicAddress`, not the base `Model`.
3. Narrow the `AdministrativeArea::query()->find()` result in `checkArea()` so PHPStan sees a single model, not a model-or-collection.
4. Leave the Gate-based authorization as is rather than add a parallel policy class, unless the owner wants the same `*Policy` shape as 092/093 for consistency.
5. Treat checkpoint 21 (exports) as **N/A — not an export-bearing catalog**, unless the owner wants one added.
6. No change to the schema, the triggers, the lifecycle (no delete; no `deleted_at`), or any user-facing behavior.

Waiting for the owner's written approval before making any of the above changes.

## Step 2 approval and the resulting work | 22 December 2026

The owner replied **"Approve as recommended"**: all 6 points of the Step 2 proposal are approved, including writing `ClinicAddressAcceptanceTest` for the paper trail.

**Done:**
1. Typing-only fixes, no behavior change: PHPDoc array/generic shapes on `SaveClinicAddressRequest::rules()`, `ClinicAddressQuery::filters()`/`::paginate()` and `ClinicAddressService::save()`; a `@property` tag on `ClinicAddress::$created_at` (typed `Carbon|CarbonImmutable`, matching what `now()` can return); `@return BelongsTo<...>` tags on its two relations; the service's two `addresses()->...` lookups annotated as `ClinicAddress`; `AdministrativeArea::query()->find()` replaced with `->whereKey(...)->first()` in `checkArea()` so PHPStan sees one model, not a model-or-collection; one redundant nullsafe (`?->value ?? ''`) in the query class rewritten as an explicit null check. Pint and PHPStan are both clean on all four files.
2. New `tests/Feature/ClinicAddressAcceptanceTest.php` (3 tests, 185 assertions combined with the existing `ClinicAddressTest`): a valid create and update succeed and each is audited with the signed actor; linking another clinic's record is rejected by the clinic-scoped route (404) and by the model's own guard (`LogicException`), with no extra audit record left by the rejected attempts; another clinic cannot read the row (list is scoped to its own clinic) or change it (same 404, and the service's own clinic-scoped lookup throws `ModelNotFoundException` for a cross-clinic id).
3. Left the Gate-based authorization as is (no new policy class).
4. 19 (delete/restore) and 21 (exports) recorded as N/A, reasons as proposed.

**Checks:** `ClinicAddressTest` and `ClinicAddressAcceptanceTest` together: 9 tests, 185 assertions, all passing. Vitest: 496 of 497 (the 1 failure is the table 094 case already noted for 093, unrelated to this table). `tsc` clean. Build passes. Pint and PHPStan clean on every file this review touched. Full PHP suite (1744 tests): 1648 passed, 3 skipped, 88 old-path errors, the 4 known `AdministratorBaselineTest` failures, and `UserRoleTest::test_local_super_admin_is_scoped_repeatable_and_cannot_delegate_the_role` — the same failure seen during 093's work, confirmed again to fail on its own, unrelated to 096's files; reported, not fixed.

No schema, migration, behavior or lifecycle change was made. The real development database was not touched by this table's review.

Proposed for acceptance: 02 Approve (the typing-only changes), 04 Model, 06 Validation, 07 Service, 22 Automated tests, 23 Acceptance tests.

## Close | 22 December 2026

**Diff reviewed:** 4 files changed (23 insertions, 4 deletions) — `SaveClinicAddressRequest`, `ClinicAddress`, `ClinicAddressQuery`, `ClinicAddressService` — all typing-only, no behavior change. 2 new files: this note and `ClinicAddressAcceptanceTest`. Every change stays inside table 096's own files.

**Test results, as last run:** `ClinicAddressTest` + `ClinicAddressAcceptanceTest` 9 tests, 185 assertions, all passing. Vitest 496 of 497 (table 094's known case). `tsc` clean. Build passes. Pint and PHPStan clean on every file touched. Full PHP suite 1648 of 1744 passed, 3 skipped, 88 old-path errors, the 4 known `AdministratorBaselineTest` failures, and `UserRoleTest`'s unrelated, pre-existing failure.

**Owner sign-off:** the owner replied **"Accept and close 096"**. Checkpoints 01–18, 20, 22, 23 are accepted; 19 and 21 are N/A as recorded above; checkpoint 24 (close) is accepted with this entry. Table 096 `clinic_addresses` is closed.

**Carried forward, not blocking the close:**
- The table 091 migration on the real development database is still pending (noted for 093 and found again for 095); this does not affect `clinic_addresses` directly, but the owner should know administrative-area guards are not yet live there.
- No browser check of the existing page was done by this session (the page was built earlier, not reviewed here beyond its translation-key completeness check).

Next table on the 095 sheet: **097** (not yet named; 095 and 096 were both out of the original numeric order — 095 is being built elsewhere, 096 was this session's pick).

## Checkpoint starting position (already true, pending the owner's written sign-off on this note)

| 01 | 02 | 03 | 04 | 05 | 06 | 07 | 08 | 09 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 | 18 | 19 | 20 | 21 | 22 | 23 | 24 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| done | — | done | done | done | done | done | done | done | done | done | done | done | done | done | done | done | done | N/A? | done | N/A? | done | — | — |

19 (delete/restore): no delete by design, nothing to restore — proposed N/A, reason above.
21 (exports): proposed N/A, reason above; owner's call.
02 (approve schema): nothing new to approve — the schema is already built; this note's Step 2 proposal is for the cosmetic typing fixes only.
23 (acceptance tests): the existing `ClinicAddressTest` covers the sheet's three acceptance cases (valid create/update audited; linking another clinic's record rejected via `assertNotFound`/clinic-scoped lookups; another clinic cannot read or change rows — covered by the 404 on cross-clinic update and the service's clinic-scoped query) but there is no test file named for "acceptance" specifically. Proposed: write one `ClinicAddressAcceptanceTest` mirroring the 092/093 pattern, for a document trail even though the behavior is already tested, OR mark 23 covered by the existing file. Owner's call; flagged, not decided here.
24 (close): open until the owner signs off.

Evidence / blockers: see above. Owner/date: pending.

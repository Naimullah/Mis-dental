# Modules 11–25 | Implementation and verification | 2 January 2027

This follows the [original inspection](modules-011-025-gap-review-2027-01-02.md). The implementation and local SQLite rollout are separate from owner acceptance.

| Modules | Result |
|---|---|
| 11 | ISO2 remains the key. Retained ISO3, sorting, paging and search. PDF and XLSX downloads require platform.countries.export. The configured owner has access. Ordinary master-data access alone does not grant export. |
| 12 | New currencies require a listed code with matching numeric minor units from [SIX List One](https://www.six-group.com/dam/download/financial-information/data-center/iso-currrency/lists/list-one.xml), snapshot 2026-09-17. Existing precision is locked. The seeder preserves existing rows. |
| 13–14, 19–21, 23, 25 | Parent translation editors submit previous values to detect duplicate creation and stale saves. Existing direct upsert callers remain compatible. Fallback uses active exact locale, base language, configured fallback locale, its base language and finally the canonical label. |
| 15 | An authorized operator can restore a missing valid FDI identity with standard mappings or rename a tooth. The catalog retains its 52-code domain. |
| 16, 20 | Added surfaces and localized names, composite translation identity, factories, idempotent seeder, permissions, transactional audits and a searchable, sortable, paginated editor. Initial codes are M, D, B, L, O, I, P and F. Codes are immutable. |
| 17–18 | New systems start inactive. Add immutable mappings inside the system workflow. Activation requires complete coverage. Standard codes remain protected. |
| 22 | Retained country-scoped license code uniqueness. Different countries can reuse a code. |
| 24 | Preserved versioned tax codes by country, code and start date. Database guards reject invalid periods, overlap and historical rate changes. Optional country-specific code, rate and period rules live in config/tax-jurisdictions.php. No statutory rates were supplied, so only general checks apply by default. |

## Local rollout

Applied only the tax guard and tooth surface migrations to local development SQLite. Verified both migration records, eight surface records, 24 translations and two retained tax versions. Registered only the seven new permission definitions, with no role grants. No production changes.

## Checks

- Production asset build passed. Confirmed the new tooth surface page in the build manifest.

- In-memory SQLite regression suite passed 270 tests with 3,329 assertions. Includes audit rollback, access denial, missing FDI restoration, complete numbering activation, export authorization, localization and tax constraints.
- Passed 42 Vitest tests, four Node country query tests, TypeScript, targeted Oxlint, targeted PHPStan, PHP syntax checks and scoped diff whitespace checks.
- Chromium with simulated Inertia data passed the surface and numbering flows at 360 and 1280 pixels in English, Dari and Pashto. Live authenticated browser acceptance remains separate.
- Rehearsed up/down/up and repeated seeding using four local reference tables copied into memory. Zero foreign key violations.
- Disposable PostgreSQL 16 schema check covered all 15 tables. A competing overlapping tax insert timed out while the first transaction was open, then failed with SQLSTATE 23P01 after commit. The next day was accepted after closing the first period. Historical rate and surface identity edits were rejected. Full PostgreSQL application testing was outside this check.

## Data review

Run `php artisan catalog:check-currencies` to report existing discrepancies. It returns a nonzero result when review is needed. The development database has 13 exceptions.

| Existing codes | Stored units | Reference |
|---|---|---|
| ALL, KPW, LAK, LBP, MGA, MMK, RSD, SOS, SYP, YER | 0 | 2 |
| IQD | 0 | 3 |
| ANG, BGN | 2 | Absent from the snapshot |

Review affected historical amounts and references before any conversion or retirement. No stored financial precision or amounts were changed.

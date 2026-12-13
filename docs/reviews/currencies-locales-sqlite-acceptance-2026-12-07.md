# Currencies and Locales — SQLite acceptance (7 December 2026)

Owner reply: **"accept currencies and locales"**, in answer to the offer to keep both exactly as they are today, SQLite scope only. PostgreSQL verification is deferred, not waived; it is still required before final acceptance.

Kept in a separate file because `Dental-MIS-v5.1-CRUD-inspection.md` was being edited by another agent; merge it into the two table sections when that report is free.

## Basis

Results recorded in the inspection report, not re-run when this was recorded:

- Currency plus country-locale integration: 70 tests / 858 assertions.
- Locales: 56 tests / 1,059 assertions.

## Accepted scope

The existing schema, authorization, audit and export behaviour of both modules, unchanged. Open design questions listed in the report (for example currency fiscal validation, locale direct-write constraints and export scope) are not implemented; the current behaviour is retained.

## Not covered

PostgreSQL, new constraints or exports, persistent migration, deployment. Any interactive browser verification still marked open in the report remains unverified.

## Next gate before patients Step 10

Clinic Branches (Table 29). Its recorded prerequisites (Countries, Table 27, Currencies, Locales) now have SQLite acceptance.

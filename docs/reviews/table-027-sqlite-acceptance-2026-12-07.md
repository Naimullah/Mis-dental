# Table 27 clinic_legal_entities — SQLite acceptance (7 December 2026)

Owner decision: **Accept Table 27 for the SQLite scope only.** PostgreSQL verification is deferred, not waived; it is still required before final acceptance.

Kept in a separate file because `Dental-MIS-v5.1-CRUD-inspection.md` was being edited by another agent; merge it into the Table 27 section when that report is free.

## Basis

The evidence recorded in the inspection report (26 of 28 checkpoints; disposable SQLite 2 tests / 62 assertions, 3 React component tests, signature and integrity checks). It was not re-run when this acceptance was recorded.

## Accepted scope

The retained ten-field, platform-only draft/register/retire workflow with encrypted tax data. No schema or authorization change.

## Not covered

PostgreSQL, tenant-admin access, persistent migration, deployment.

## Next gates before patients Step 10

Currencies and Locales acceptance, then Clinic Branches.

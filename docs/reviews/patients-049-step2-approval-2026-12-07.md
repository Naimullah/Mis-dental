# Table 049 patients — Step 2 owner approval (7 December 2026)

Owner replied "Approve as recommended" to the Step 1 findings. Kept in a separate file because `Dental-MIS-v5.1-CRUD-inspection.md` was being edited by another agent; merge it into the Table 49 tracker when that report is free.

## Approved

1. Optional `preferred_calendar_code` and `preferred_numbering_system_code` are left out of `patients` for now.
2. No delete or restore: patient records are retained, no `deleted_at`/SoftDeletes. Use `inactive` or `deceased`. Micro-checkpoint 19 is NOT APPLICABLE for this reason.
3. State changes as built: `active` <-> `inactive`; either -> `deceased`; `deceased` and `merged` are final. No workflow sets `merged`; no automatic merge.

The 18 core columns were already approved earlier (see the Table 49 tracker).

## Not covered by this approval

- PostgreSQL trigram name-search design.
- Provisioning of a disposable PostgreSQL database.
- Any persistent migration, seed, permission grant or deployment.

## Still blocking Step 10 (patient service)

Locales and Clinic Branches have no SQLite sign-off. Clinic Branches also needs Table 27 (clinic_legal_entities) and Currencies accepted.

No application code, schema or data was changed, and no tests were run.

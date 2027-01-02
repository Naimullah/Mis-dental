# DentalMIS implementation review

2 January 2027

This is a source and isolated-test update to the original evidence audit. No existing database was migrated, seeded, restored or corrected. No production service was changed. The original workbook and report retain their original observations.

## Reading the evidence

- [Implementation status](Implementation-status.csv) retains all 581 issue IDs with priority, checkpoint, current disposition, evidence, owner and original acceptance condition. A passing test is limited to the named case. No disposition constitutes release approval.
- [Fresh schema comparison](Fresh-schema-comparison.csv) checks 1,726 proposed fields against a new in-memory SQLite installation. All 219 proposed table names exist. 1,646 fields match by name and required versus optional presence, 55 differ in presence and 25 lack an exact field name. The last column documents possible mappings for all 25. Matching names do not prove equivalent constraints, capacity, behavior, migration compatibility or correct data.
- The [original workbook](DentalMIS-v5.1-Evidence-Audit.xlsx) remains the reference for source observations, screenshots, historical reports, severity and reproduction steps.

## Operational changes

| Area | Behavior in the updated source | Remaining review |
| --- | --- | --- |
| Payroll | One pending installment at a time. The default pays the outstanding amount. Explicit amounts must be positive and within approved net. Posted amounts reduce the next limit. Settlement and linked commissions move to paid together. Reversing an installment restores its share. | Four-place storage follows existing payroll snapshots. Reconcile currency exceptions before changing historical precision. |
| Commission | Restricted contract administration records a signature date and a document reference. The branch-local allocation date must match signed approved terms and a valid assignment. A single signed procedure must identify the dentist. Manual charges, multiple lines and ambiguous matches stay in the review list. | The reference is an administrator attestation. The app does not verify a document signature. Existing approvals need evidence. The test case of 35% on 23,200 produces 8,120. No rate was imposed on other contracts. No historical commission was posted. |
| Journals | Existing supplier and laboratory posting rules remain. The read-only command `php artisan finance:review-journals <clinic-id>` checks source links and reports unmapped sources. Add `--ids` for internal record IDs. Exit 0 means no flags, 1 means review items and 2 means invalid clinic. Period close displays and records the draft count. | This is an exception list. Source and settlement may both appear. Do not sum these counts as monetary discrepancies. Finance must approve mappings, recognition, accounting dates and hard close conditions. No automatic journals were added. |
| Inventory | Source staff add items and approve. Posting requires transfer update and stock posting access at the relevant end. Shipment and receipt retain the lot and cost and update balances from the ledger. A retry does not duplicate movements. | Inconsistent historical cost evidence and currency differences require review. Existing restrictions on expired lots, inactive items and closed locations remain. Quarantine, late corrections and transfers expiring in transit still require an approved workflow. |
| Scheduling | Branch schedule create and update grants govern requests and decisions on dentist time off. Overlap uses UTC instants converted from branch-local input. Adjacent slots remain open. Dashboard counts use branch-local dates and current permissions. | Existing bookings are preserved. No automatic cancellation or patient notification. Confirm whether time off also needs a separate HR approver. |
| Clinical | Dental findings support creation-only surface links. Prescription item selection preserves the medicine ID separately from text. Editing the name clears a mismatched link. Ingredient changes invalidate draft review context. Missing links are visible for manual review. | No automatic medication matching or clinical decision. Historical prescriptions and teeth remain unchanged. Review legacy drafts again if their review context has changed. |
| Language and audit | Added the 109 cited keys in Dari and Pashto, local validation messages and new UI text. Restoring a clinic translation retains its identity and records a restoration. | Native-language review and visual checks of RTL layouts and print output remain. |
| Website, portal, offline and exports | Added storage, scoped relationships and internal checks. Tests cover publication withdrawal, patient links, token reuse and expiry, export revocation and pending mutations on a revoked device. | No public routes were enabled. Authentication, content administration and sanitization, booking finalization, offline transport, record-version conflict handling, worker integration and secure file delivery require end-to-end implementation and testing. |

## Migration boundaries

Eight migrations are ordered from `2027_01_02_101000` through `2027_01_02_101700` in the domain subdirectories of `database/migrations`. Several preserve financial or clinical history by refusing rollback. The stock migration verifies the expected SQLite trigger definitions before extending them. A different trigger definition requires a separate compatibility review. PostgreSQL compatibility has not been demonstrated.

The publication schemas use additional clinic and website keys on translated content. Portal password storage allows a full framework password hash. Offline receipt time is required, processing time is assigned at completion, and a pending export may lack its final storage key. These are implementation choices to review against the tracker. Adding report permission definitions does not grant those permissions to a role.

## Verification boundary

Tests used synthetic data on in-memory SQLite. The standalone comparison test asserts testing mode, no cached configuration and an in-memory SQLite connection before refreshing the database. With `DENTAL_REVIEW_SCHEMA=1`, `tests/Feature/AuditSchemaCoverageTest.php` also reads the original workbook and refreshes the comparison CSV. SQLite integrity and foreign-key checks passed.

| Check | Result |
| --- | --- |
| Combined backend regression selection | 188 passed, 4,230 assertions |
| Later stock, access, dashboard and permission selection | 22 passed, 382 assertions |
| Frontend selection | 75 passed across 12 files |
| TypeScript | Passed with no diagnostics |
| Tax interval and rollback selection | 3 passed, 18 assertions |
| Fresh schema and tracker comparison | 1 passed, 1,752 assertions |

The selections overlap. Counts are separate runs and should not be added.

### Reproduce the principal checks

Use a disposable testing environment with SQLite in memory, no database URL, array cache and sessions, and no cached configuration. The project PHPUnit configuration selects in-memory SQLite. Confirm the effective environment before running any database-backed test. The additional schema comparison requires the audit workbook, PHP Zip and SimpleXML.

```text
vendor/bin/phpunit --no-extensions --do-not-cache-result --filter 'PublicationAccessTest|DashboardTest|AuditLocaleCoverageTest|DoctorCommissionEntryTest|PayrollPaymentTest|DentalFindingAccessTest|DentalFindingSchemaTest|ClinicTranslationAuditTest|DentistScheduleAccessTest|AppointmentAccessTest|AppointmentHoldAccessTest|StockBalanceTest|StockTransferTest|PrescriptionItemTest|PrescriptionSafetyReviewTest|PatientRefundTest|AccountingPeriodTest|UserListingTest|SupplierPaymentTest|InventoryItemUnitTest|MigrationSectionDiscoveryTest|InvoiceCalculatorTest|PatientBranchAccessHttpTest|PatientBranchAccessAuthorizationTest|AuditLogBranchTest'
vendor/bin/phpunit --no-extensions --do-not-cache-result --filter 'test_shipping_and_receiving_six|StockTransferTest|PublicationAccessTest|DashboardTest|PermissionCatalogTest'
vendor/bin/phpunit --no-extensions --do-not-cache-result --filter 'TaxCodeVersionTest|SoftDeleteMigrationTest|test_hardened_announcement_translations_refuse_rollback'
node_modules/.bin/vp test run tests/frontend/stock-transfers.test.tsx tests/frontend/prescription-items.test.tsx tests/frontend/prescriptions.test.tsx tests/frontend/prescription-safety-reviews.test.tsx tests/frontend/medicines.test.tsx tests/frontend/dentist-schedules.test.tsx tests/frontend/doctor-commission-entries.test.tsx tests/frontend/dental-findings.test.tsx tests/frontend/payroll-payments.test.tsx tests/frontend/doctor-contracts.test.tsx tests/frontend/accounting-periods.test.tsx tests/frontend/financial-transfers.test.tsx
node_modules/.bin/tsc --noEmit
```

This was a shared working tree. Other edits were present during the checks. These targeted runs cover the affected workflows. The full suite was not run against a pinned commit. The tests do not establish browser acceptance, build identity, restored backup fidelity, data import correctness, performance at clinic scale or release authorization.

## Outstanding decisions and evidence

1. Reconcile proposed field limits, nullability and identities before importing records. The tracker includes specification conflicts and advisory indexes. Benchmark index candidates against representative workloads.
2. Finance owners must confirm posting mappings, commission splits, rounding of partial receipts, cutoff time zones and late stock correction rules. Unmatched records remain review items.
3. Historical screenshots and PDFs require a matching source build, export templates and traceable records. Source tests cannot certify the previously rendered pages or reconstruct missing event and ownership links.
4. Database rollout, correction of stored currency precision, legacy import, recovery rehearsal, branch pilot and production validation remain outside this run. Preserve existing records until the relevant changes are separately authorized.

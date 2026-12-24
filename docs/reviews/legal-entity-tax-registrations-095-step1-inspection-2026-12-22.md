# 095 legal_entity_tax_registrations | 22 December 2026

R2.1 | T01 Clinic/legal entity and organization setup | SQLite

## Inspection and approval

The [existing migration](../../database/migrations/clinics/2026_11_29_060000_create_legal_entity_tax_registrations_table.php), model, routes in clinics.php, requests, service, query, platform page and demo seed predate this review. The development SQLite table had zero rows. The platform listing could query all clinics. There was no dedicated clinic policy or factory. The original two PHP tests passed with 69 assertions on in-memory SQLite. Three React tests passed.

Neither legacy SQLite database nor the migration directory in D:\dental\dentalMIS contains a separate registration table. The legacy clinic_legal_entities table in p03_dev.sqlite has id, clinic_id, country_iso2, legal_name, company_registration_no, tax_registration_no, status and created_at. Its optional tax_registration_no VARCHAR(100) has no type or validity dates. No automatic import was approved.

[Clinic legal entities](table-027-sqlite-acceptance-2026-12-07.md) and [clinics](Dental-MIS-v5.1-CRUD-inspection.md) have SQLite acceptance. PostgreSQL verification remains outstanding.

The owner replied “Approve 01–02 as recommended and implement and test on SQLite” on 22 December 2026. This covers the eight definitions below, clinic-only access replacing the platform routes, preserved history, the additive SQLite replacement guard, audited synthetic seeding, factory, three-language UI and tests.

| Column | Accepted definition |
| --- | --- |
| id | Required BIGINT identity PK, SQLite INTEGER equivalent |
| clinic_id | Required BIGINT FK to clinics.id |
| legal_entity_id | Required BIGINT, restrictive composite FK with clinic_id to clinic_legal_entities(clinic_id, id) |
| tax_type | Required VARCHAR(40) |
| tax_number_encrypted | Required TEXT, encrypted and write-only in the application |
| valid_from | Required DATE for whole-day validity |
| valid_until | Optional DATE, inclusive |
| created_at | Required UTC DATETIME on SQLite, existing TIMESTAMP on PostgreSQL |

The two date type differences from the proposed TIMESTAMPTZ fields were approved. The existing index starts with clinic_id and legal_entity_id and continues with tax_type and valid_from. Registrations are retained and can be ended once. No deleted_at or automatic restore.

## Owner tracker

[x] 01 Inspect | [x] 02 Approve schema | [ ] 03 Migration | [ ] 04 Model

[ ] 05 DB integrity | [ ] 06 Validation | [ ] 07 Service | [ ] 08 Authorization

[ ] 09 Audit | [ ] 10 HTTP | [ ] 11 Listing | [ ] 12 Search

[ ] 13 Sorting | [ ] 14 Filtering | [ ] 15 Pagination | [ ] 16 React UI

[ ] 17 Create | [ ] 18 Update | [ ] 19 Delete / restore | [ ] 20 Localization

[ ] 21 Exports | [ ] 22 Automated tests | [ ] 23 Acceptance tests | [ ] 24 Close

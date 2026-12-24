# S01 patient registration and medical history

Inspection on 21 December 2026 against the supplied 109-column S01 sheet and the current Laravel/React working tree.

**8 of 11 tables exist in a fresh SQLite migration.** Of 109 requested columns, 73 are present by name. The three absent tables account for 34 columns. The owner deferred the other two. All 73 matched columns agree on nullability. This count measures schema coverage only. It does not establish workflow acceptance or PostgreSQL compatibility.

## Findings in priority order

### 1. Reopening a medical condition loses the recorded resolution date

**Reproduced with synthetic data.** A condition began on 1 January 2025 and was resolved on 5 January. Reopening returned the same row to active, with the original onset and a null resolution date. The signed change fields in the test were `branch_id` and `status`. The time someone recorded the change cannot tell us the date they entered for resolution. The [service](../../app/Services/Patients/PatientMedicalConditionService.php#L55) also prevents a second entry for the same condition while an earlier non-error entry exists, even after resolution.

**Decision needed.** Distinguish correction of a mistaken resolution from a new episode. Preserve the earlier episode or append a protected transition record containing the effective dates, actor and recording time. Keep clinical notes out of general audit details. Test backdated resolution, reopening, recurrence and correction separately.

### 2. A review date can describe an older version of an allergy

**Reproduced with synthetic data.** After a review, changing severity from mild to severe the next day kept the original `reviewed_at`. The [edit and review paths](../../app/Services/Patients/PatientAllergyService.php#L62) are separate. The [database guard](../../database/migrations/patients/2026_12_16_030000_create_patient_allergies_table.php#L60) preserves the review date. The [patient screen](../../resources/js/components/patients/patient-allergies.tsx#L260) displays that date without indicating that the details changed afterward.

**Recommendation.** Keep the last review as history. Show “Changed since review” when substance, reaction or severity changes. Tie a new review to the version reviewed. Test that a later review clears the indicator, including edits made within the same second.

### 3. Duplicate warnings have no review queue or saved outcome

[Registration](../../app/Services/Patients/PatientService.php#L36) creates a patient and checks authorized records for matching normalized first and last names. The [controller](../../app/Http/Controllers/Clinic/Patients/PatientController.php#L180) displays a warning. A shared name can trigger a false match, while a spelling variation can be missed. The PHP comparison iterates over visible records inside the registration transaction. Its cost grows with the number of records when no match is found. No performance benchmark was run.

**Recommendation.** Add a review workflow with two same-clinic patient references, distinct patient IDs and a rule preventing the same open pair in either order. Define allowed outcomes and require reviewer, decision time and outcome together on completion. Keep review separate from merging. [The patient approval](patients-049-step2-approval-2026-12-07.md#L7) explicitly excludes automatic merging.

### 4. Two other patient workflows are absent

- **Addresses.** Define how to handle missing street names and administrative areas, overlapping validity periods and address history. Check that the selected area belongs to the selected country. [The reference migration](../../database/migrations/reference-data/2026_11_22_000006_create_administrative_areas_table.php#L23) already provides a unique country and area pair.
- **Identity documents.** Decide whether unknown issue dates are allowed, what one primary document means, who may verify a document, and how to record the verifier. Define the duplicate-matching scope, display masking, retention and key management before collecting real document numbers. [Document types](../../database/migrations/reference-data/2026_11_22_000009_create_identity_document_types_table.php#L25) already support a country and document-type pair.
- For both tables, use a composite clinic and patient reference. The sheet's separate foreign keys alone do not guarantee that the patient belongs to the selected clinic.

### 5. The sheet understates which data needs restricted handling

The Sensitive column has blanks for contact names, communication values and normalized copies, blood group, condition links, allergy details, dose and frequency, and parts of the address. Some fields identify a person only when combined. Review permissions, masking, exports, logs and test fixtures for the complete record. This is a classification gap in the sheet. No disclosure of actual patient data was observed or tested.

### 6. PostgreSQL readiness is incomplete

The [patient migration](../../database/migrations/patients/2026_12_06_010000_create_patients_table.php#L12) has both SQLite and PostgreSQL paths. Six other S01 migrations explicitly require SQLite. The [patient condition migration](../../database/migrations/patients/2026_12_16_020000_create_patient_medical_conditions_table.php#L11) uses SQLite-specific SQL such as AUTOINCREMENT, strftime and RAISE. Supporting PostgreSQL requires equivalent migrations, constraints, timestamp handling and tests for the seven dependent tables and their prerequisites. No PostgreSQL connection was used.

## Table comparison

The count is the number of sheet columns found, excluding extra application fields.

| Table | Found / listed | Observation |
| --- | ---: | --- |
| medical_conditions | 4 / 4 | The [seeder](../../database/seeders/MedicalConditions/MedicalConditionSeeder.php) intentionally keeps four candidates inactive. New entries require an active option. Check approved catalog availability before rollout. |
| patients | 18 / 20 | The two [deferred preferences](patients-049-step2-approval-2026-12-07.md#L7) are calendar and numbering system. The app also links gender_code to genders.code. |
| patient_contacts | 10 / 10 | One live primary contact per patient. A contact person is distinct from a patient's own communication method. |
| patient_medical_conditions | 10 / 10 | Reopening loses the previous resolution date. Exact onset is required and fixed. Decide how to handle unknown onset. |
| patient_allergies | 9 / 9 | Review timestamp survives subsequent edits. Creator and updater are tracked. |
| patient_addresses | 0 / 14 | No implementation found. Address validity, country consistency and incomplete addresses need rules. |
| patient_identity_documents | 0 / 12 | No implementation found. Verification, restricted display and duplicate handling need rules. |
| patient_communication_methods | 8 / 8 | [Verification was deferred](patients-052-step2-approval-2026-12-12.md#L17). One primary per method type is supported. Presence of a phone number does not establish verification. |
| patient_medications | 10 / 10 | Start date, dose and frequency are required. Decide how staff should record partially known histories without inventing values. |
| patient_duplicate_reviews | 0 / 8 | A registration warning exists. There is no persisted candidate pair, decision or reviewer workflow. |
| medical_condition_translations | 4 / 4 | Localization and fallback exist. [Clinical label approval](clinic-modules-048-061-repair-2026-12-17.md) remains separate from translation availability. |

## Evidence and limits

- Parsed all 109 spreadsheet rows and compared them to SQLite table metadata after migrating a fresh in-memory database. Searched the working tree for migrations, services, routes, screens and tests. The findings describe source behavior, not a deployed database.
- **PHP** passed 123 tests with 2,731 assertions across 22 feature files covering patient registration, numbering, profile access, contacts, communications, medical conditions and translations, allergies and medications.
- **Frontend** passed 30 tests across seven Vitest files covering patients, contacts, communication methods, clinical modules, allergies, medications and condition translations.
- **Supplemental checks** used synthetic fixtures and the application services in memory to reproduce the two history findings. These observations are outside the passing regression suite. No live browser, deployment or load test was performed.
- No application code, persistent database, grants or approval trackers were changed. This report does not sign off any module or change the status of 086 or 087.

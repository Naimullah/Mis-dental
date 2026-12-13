# Services and pricing: schema draft for approval (tables 41–47)

**Status: DRAFT, awaiting written approval.** No migration, code or database change has been made.

Source: `Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md`, Module 05 (a v5 proposal, not an approved policy). Conventions follow the existing departments, HR translation and subscription plan price migrations.

## Rules for all seven tables

- Forward migrations only; SQLite and PostgreSQL guards in each.
- Text is trimmed, non-blank and length-checked in the database.
- Foreign keys restrict update and delete.
- Parents are deactivated, never deleted. Identity columns (ids, clinic, parent, locale) never change.
- Every write is validated, transactional and recorded in the signed audit log.
- Access is denied by default.

## 41. service_categories (platform catalog)

| Column    | Type            | Rule                                                             |
| --------- | --------------- | ---------------------------------------------------------------- |
| id        | BIGINT identity | PK                                                               |
| code      | VARCHAR(40)     | required, unique ignoring case, fixed after create               |
| name      | VARCHAR(160)    | required                                                         |
| parent_id | BIGINT NULL     | FK service_categories.id; not itself, no cycles (database guard) |
| is_active | BOOLEAN         | required, default true                                           |

## 42. service_category_translations

**Not in the source document; these columns are my proposal.**

| Column       | Type         | Rule                              |
| ------------ | ------------ | --------------------------------- |
| category_id  | BIGINT       | PK part, FK service_categories.id |
| locale_code  | VARCHAR(20)  | PK part, FK locales.code          |
| display_name | VARCHAR(160) | required                          |

## 43. services (platform catalog)

| Column                   | Type            | Rule                                               |
| ------------------------ | --------------- | -------------------------------------------------- |
| id                       | BIGINT identity | PK                                                 |
| category_id              | BIGINT          | required, FK service_categories.id                 |
| code                     | VARCHAR(40)     | required, unique ignoring case, fixed after create |
| name                     | VARCHAR(180)    | required                                           |
| default_duration_minutes | SMALLINT NULL   | 1–1440 (proposed limit)                            |
| is_active                | BOOLEAN         | required, default true                             |

## 44. service_translations

| Column       | Type         | Rule                                     |
| ------------ | ------------ | ---------------------------------------- |
| service_id   | BIGINT       | PK part, FK services.id                  |
| locale_code  | VARCHAR(20)  | PK part, FK locales.code                 |
| display_name | VARCHAR(180) | required                                 |
| description  | TEXT NULL    | at most 4000 characters (proposed limit) |

## 45. clinic_services

| Column                   | Type            | Rule                                                                 |
| ------------------------ | --------------- | -------------------------------------------------------------------- |
| id                       | BIGINT identity | PK; also UNIQUE (clinic_id, id) for tenant-safe child keys           |
| clinic_id                | BIGINT          | required, FK clinics.id                                              |
| service_id               | BIGINT NULL     | FK services.id; empty means the clinic's own service                 |
| code                     | VARCHAR(50)     | required, unique within the clinic ignoring case, fixed after create |
| display_name             | VARCHAR(180)    | required                                                             |
| default_duration_minutes | SMALLINT NULL   | 1–1440; empty falls back to the catalog service                      |
| is_active                | BOOLEAN         | required, default true                                               |

## 46. clinic_service_translations

**Not in the source document; these columns are my proposal.**

| Column            | Type         | Rule                                                 |
| ----------------- | ------------ | ---------------------------------------------------- |
| clinic_id         | BIGINT       | required, FK clinics.id                              |
| clinic_service_id | BIGINT       | PK part; composite FK (clinic_id, clinic_service_id) |
| locale_code       | VARCHAR(20)  | PK part, FK locales.code                             |
| display_name      | VARCHAR(180) | required                                             |
| description       | TEXT NULL    | at most 4000 characters (proposed limit)             |

## 47. clinic_service_prices

| Column            | Type            | Rule                                                                              |
| ----------------- | --------------- | --------------------------------------------------------------------------------- |
| id                | BIGINT identity | PK                                                                                |
| clinic_id         | BIGINT          | required, FK clinics.id                                                           |
| clinic_service_id | BIGINT          | required; composite FK (clinic_id, clinic_service_id)                             |
| currency_code     | CHAR(3)         | required, FK currencies.code                                                      |
| unit_price        | NUMERIC(18,4)   | required, 0 to 99999999999.9999; decimals no more than the currency's minor units |
| effective_from    | DATE            | required                                                                          |
| effective_to      | DATE NULL       | later than effective_from; the end date itself is excluded                        |
| is_active         | BOOLEAN         | required                                                                          |

- Index (clinic_id, clinic_service_id, currency_code, effective_from).
- No two active periods overlap for the same clinic service and currency (database guard).
- The upper limit keeps values exact in SQLite, as for subscription plan prices.
- The earlier inspection report proposed NUMERIC(19,4). This draft follows the source document's NUMERIC(18,4).

## Decisions needed

| No. | Question                                                                                         | Recommendation                                                                                                 |
| --- | ------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------- |
| S1  | Approve the five documented tables and the two proposed translation tables?                      | Approve both                                                                                                   |
| S2  | Who maintains the catalog (41–44)?                                                               | Platform accounts only, with view and manage permissions                                                       |
| S3  | Who maintains clinic services and prices (45–47)?                                                | Platform accounts for now, with separate view and manage permissions; clinic-admin self-service decided later  |
| S4  | Can a price that has started be changed?                                                         | No. It only receives an end date, once; a change is a new price. New prices never start in the past (UTC date) |
| S5  | What does is_active on a price mean?                                                             | An unstarted price can be removed or deactivated; a started one is ended by date and stays active as history   |
| S6  | May a service be added under an inactive category, or a clinic service from an inactive service? | No; existing records stay as they are                                                                          |
| S7  | Starter data?                                                                                    | None; categories and services are entered by the platform                                                      |
| S8  | Category depth?                                                                                  | Any depth, cycles refused                                                                                      |

## Outside this draft

- `specialties` and `branch_service_prices` are in Module 05 but not in your list.
- Copying a price onto invoices and treatment plans belongs to those modules.
- No PDF or Excel exports unless you approve them.
- PostgreSQL acceptance needs a disposable database from you.

## Order of work after approval

41 → 42 → 43 → 44 → 45 → 46 → 47. Each table gets migration, model, factory, access rules, screen in English, Dari and Pashto, and tests.

## Owner approval and Table 41 result (6 December 2026)

The owner replied "Approve as recommended": S1–S8 are adopted as recommended. Work proceeds one table at a time; this section records table 41. **Implemented and verified on SQLite; owner sign-off pending. Nothing committed; the migration has not been applied to the development database.**

- **Added:** migration `2026_12_05_000000_create_service_categories_table.php`, `ServiceCategory` model and factory, `ServiceCategories` service, controller, `routes/service-categories.php`, the page `platform/master-data/service-categories`, a Master Data menu entry, permissions `platform.service_categories.view` and `.manage` (manage covers view), Dari and Pashto text.
- **Database guards:** unique code ignoring case, fixed code, name and code length, no self-parent or cycle, no delete.
- **Rules:** a new or changed parent must be active (S6); depth is unlimited and cycles are refused (S8); no starter data (S7); platform accounts only (S2). Search covers code and name.
- **Audit:** create, update, deactivate and reactivate record old and new values; a refused write records nothing.
- **Tests:** `ServiceCategoryTest` (4 tests, 65 assertions) and `service-categories.test.tsx` (3). Full run: 902 backend tests, 176 frontend component tests plus 4 query tests, type check and production build passed.
- **Browser (disposable SQLite):** list, duplicate-code refusal ignoring case, create, create under a parent, search, English, Dari and Pashto right-to-left. Audit check: 2 events, 0 invalid signatures, integrity `ok`, 0 foreign-key violations.
- **Not checked:** the edit form and deactivation in the browser, a view-only account in the browser (covered by tests), mobile width, PostgreSQL (the PostgreSQL trigger is written but has not run), native-speaker review of the new Dari and Pashto text. The permission sync has not been run on the development database.
- **Next:** table 42 `service_category_translations` after sign-off.

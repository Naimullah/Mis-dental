<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Patients\PatientAddressService;
use App\Services\Patients\PatientAllergyService;
use App\Services\Patients\PatientCommunicationMethodService;
use App\Services\Patients\PatientDuplicateReviewService;
use App\Services\Patients\PatientMedicalConditionService;
use App\Services\Patients\PatientMedicationService;
use App\Services\Patients\PatientRegistry;
use App\Services\Patients\PatientService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PatientRegistryPostgresTest extends TestCase
{
    public function test_disposable_postgres_patient_registry(): void
    {
        if (! getenv('S01_PG_DIR') || ! getenv('S01_PG_PORT') || ! getenv('S01_PG_PASSWORD')) {
            $this->markTestSkipped('Requires an explicitly approved local disposable S01 cluster.');
        }
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $original = DB::getDefaultConnection();
        $schema = 's01_'.bin2hex(random_bytes(8));
        config(['database.connections.s01' => [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => (int) getenv('S01_PG_PORT'), 'database' => 'postgres',
            'username' => 's01_test', 'password' => trim(getenv('S01_PG_PASSWORD')), 'charset' => 'utf8', 'prefix' => '', 'search_path' => $schema,
        ], 'patient-registry.lookup_key' => str_repeat('k', 32), 'patient-registry.delivery_url' => 'https://verify.invalid/send', 'patient-registry.delivery_token' => 'synthetic']);
        DB::setDefaultConnection('s01');
        try {
            $actual = realpath(DB::scalar('SHOW data_directory'));
            $this->assertNotFalse($actual);
            $this->assertSame(realpath(getenv('S01_PG_DIR')), $actual);
            DB::beginTransaction();
            DB::statement("CREATE SCHEMA $schema");
            DB::statement("SET LOCAL search_path TO $schema");
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->assertSame($schema, DB::scalar('SELECT current_schema()'));
            $this->parents();
            $migrations = array_merge(
                glob(database_path('migrations/clinics/*_create_clinic_settings_table.php')),
                glob(database_path('migrations/patients/*_create_patients_table.php')),
                glob(database_path('migrations/patients/*_create_patient_number_sequences_table.php')),
                glob(database_path('migrations/patients/2026_12_08_*.php')),
                glob(database_path('migrations/medical-conditions/*.php')),
                glob(database_path('migrations/patients/*_create_patient_communication_methods_table.php')),
                glob(database_path('migrations/patients/*_create_patient_contacts_table.php')),
                glob(database_path('migrations/patients/*_create_patient_medical_conditions_table.php')),
                glob(database_path('migrations/patients/*_create_patient_allergies_table.php')),
                glob(database_path('migrations/patients/*_create_patient_medications_table.php')),
                glob(database_path('migrations/patients/*_add_patient_history_and_registry.php')),
                glob(database_path('migrations/patients/2026_12_31_210*.php')),
            );
            $this->assertCount(20, $migrations);
            foreach ($migrations as $file) {
                (require $file)->up();
            }

            $actor = (new User)->forceFill(['id' => 1, 'scope' => 'clinic']);
            $branch = ClinicBranch::findOrFail(1);
            $patients = app(PatientService::class);
            $data = ['first_name' => 'Demo', 'last_name' => 'Patient', 'birth_date_precision' => 'unknown'];
            $id = $patients->register($actor, $branch, $data)['patient']->id;
            $this->assertTrue($patients->register($actor, $branch, $data)['likelyDuplicate']);
            $registry = app(PatientRegistry::class);
            app(PatientDuplicateReviewService::class)->decide($actor, $branch, $id, 1, 'distinct', null);
            app(PatientAddressService::class)->save($actor, $branch, $id, ['address_type' => 'current', 'administrative_area_id' => 1, 'street_address' => 'Sample', 'city_or_locality' => 'Demo']);
            app(PatientAddressService::class)->end($actor, $branch, $id, 1);
            $documents = app(\App\Services\Patients\PatientIdentityDocumentService::class);
            $documents->change($actor, $branch, $id, 'document', ['document_type_id' => 1, 'document_number' => 'DEMO1234', 'issued_on' => '2024-01-01']);
            $documents->change($actor, $branch, $id, 'verifyDocument', ['document_number' => 'DEMO1234'], 1);
            $documents->change($actor, $branch, $id, 'primary', [], 1);
            $profile = $registry->profile($branch, $id, $actor);
            $this->assertSame('distinct', $profile['reviews'][0]->result);
            $this->assertNotNull($profile['addresses'][0]->valid_to);
            $this->assertSame('••••1234', $profile['documents'][0]->masked);
            $this->assertTrue($profile['documents'][0]->is_primary);
            DB::table('medical_conditions')->insert(['code' => 'DEMO', 'name' => 'Fixture']);
            DB::table('medical_condition_translations')->insert(['condition_id' => 1, 'locale_code' => 'en', 'display_name' => 'Translated']);
            $conditions = app(PatientMedicalConditionService::class);
            $conditions->save($actor, $branch, $id, null, ['condition_id' => 1, 'onset_on' => '2025-01-01']);
            $conditions->save($actor, $branch, $id, 1, ['status' => 'resolved', 'resolved_on' => '2025-01-03']);
            $conditions->save($actor, $branch, $id, 1, ['status' => 'active']);
            $this->assertSame('2025-01-03', DB::table('patient_condition_events')->orderByDesc('id')->value('previous_resolved_on'));
            $this->assertSame('Translated', $conditions->profile($branch, $id, self::GRANTS)['options'][0]['name']);
            $allergies = app(PatientAllergyService::class);
            $allergies->create($actor, $branch, $id, ['substance_name' => 'Example', 'reaction' => 'Test', 'severity' => 'mild']);
            $allergies->review($actor, $branch, $id, 1);
            $allergies->update($actor, $branch, $id, 1, ['severity' => 'severe']);
            $this->assertSame(['reviewed', 'updated'], DB::table('patient_allergy_events')->orderBy('id')->pluck('action')->all());
            app(PatientMedicationService::class)->create($actor, $branch, $id, [
                'medication_name' => 'Example', 'dose_text' => 'Sample', 'frequency_text' => 'Example', 'started_on' => '2025-01-01',
            ]);
            $this->assertSame(1, DB::table('patient_medications')->count());
            DB::table('patient_contacts')->insert(['clinic_id' => 1, 'patient_id' => $id, 'contact_name' => 'Example', 'relationship' => 'other',
                'contact_type' => 'other', 'email' => 'sample@example.org', 'created_at' => now(), 'updated_at' => now()]);
            Http::preventStrayRequests();
            Http::fake(['verify.invalid/*' => Http::response([], 202)]);
            $methods = app(PatientCommunicationMethodService::class);
            $method = $methods->create($actor, $branch, $id, ['value' => 'sample@example.org', 'method_type' => 'email', 'is_primary' => true]);
            $methods->sendCode($actor, $branch, $id, $method->id);
            $methods->confirmCode($actor, $branch, $id, $method->id, Http::recorded()->last()[0]->data()['code']);
            $this->assertNotNull($method->refresh()->verified_at);
            $this->assertGreaterThan(10, DB::table('audit_logs')->count());
            foreach (['patient_medical_conditions', 'patient_condition_events', 'patient_allergies', 'patient_allergy_events',
                'patient_medications', 'patient_addresses', 'patient_identity_documents', 'patient_duplicate_reviews', 'patient_contacts',
                'patient_communication_methods', 'medical_condition_translations', 'medical_conditions'] as $table) {
                try {
                    DB::transaction(fn () => DB::table($table)->delete());
                    $this->fail("Deletion accepted for $table");
                } catch (QueryException $error) {
                    $this->assertSame('P0001', $error->getCode());
                }
            }
        } finally {
            DB::rollBack(0);
            DB::setDefaultConnection($original);
            DB::purge('s01');
        }
    }

    private const GRANTS = [
        P::VIEW_PATIENTS, P::CREATE_PATIENTS, P::UPDATE_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA,
        P::VIEW_PATIENT_DOCUMENTS, P::CREATE_PATIENT_DOCUMENTS, P::UPDATE_PATIENT_DOCUMENTS,
        P::VIEW_PATIENT_DUPLICATE_REVIEWS, P::CREATE_PATIENT_DUPLICATE_REVIEWS, P::UPDATE_PATIENT_DUPLICATE_REVIEWS,
        P::VIEW_PATIENT_ADDRESSES, P::MANAGE_PATIENT_ADDRESSES, P::VERIFY_PATIENT_CONTACT,
        P::VIEW_PATIENT_ALLERGIES, P::CREATE_PATIENT_ALLERGIES, P::UPDATE_PATIENT_ALLERGIES,
        P::VIEW_PATIENT_MEDICAL_CONDITIONS, P::CREATE_PATIENT_MEDICAL_CONDITIONS, P::UPDATE_PATIENT_MEDICAL_CONDITIONS,
        P::VIEW_PATIENT_MEDICATIONS, P::CREATE_PATIENT_MEDICATIONS,
    ];

    private function parents(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE clinics (id bigint PRIMARY KEY, status text);
            INSERT INTO clinics VALUES (1,'active');
            CREATE TABLE clinic_branches (id bigint PRIMARY KEY, clinic_id bigint, status text, UNIQUE(clinic_id,id));
            INSERT INTO clinic_branches VALUES (1,1,'active');
            CREATE TABLE users (id bigint PRIMARY KEY, is_active boolean, scope text);
            INSERT INTO users VALUES (1,true,'clinic');
            CREATE TABLE user_branch_memberships (id bigint, user_id bigint, branch_id bigint, clinic_id bigint,
                status text, starts_at timestamptz, ends_at timestamptz);
            INSERT INTO user_branch_memberships VALUES (1,1,1,1,'active','2020-01-01',NULL);
            CREATE TABLE roles (id bigint, scope text, clinic_id bigint);
            INSERT INTO roles VALUES (1,'clinic',1);
            CREATE TABLE user_branch_roles (membership_id bigint, role_id bigint);
            INSERT INTO user_branch_roles VALUES (1,1);
            CREATE TABLE permissions (id bigint, code text, deleted_at timestamptz);
            CREATE TABLE role_permissions (role_id bigint, permission_id bigint);
            CREATE TABLE tooth_numbering_systems (code varchar(32) PRIMARY KEY);
            INSERT INTO tooth_numbering_systems VALUES ('fdi');
            CREATE TABLE genders (code varchar(40) PRIMARY KEY);
            CREATE TABLE locales (code varchar(20) PRIMARY KEY);
            INSERT INTO locales VALUES ('en');
            CREATE TABLE countries (iso2 char(2) PRIMARY KEY);
            INSERT INTO countries VALUES ('AF');
            CREATE TABLE administrative_areas (id bigint PRIMARY KEY,country_code char(2),canonical_name text,is_active boolean, UNIQUE(country_code,id));
            INSERT INTO administrative_areas VALUES (1,'AF','Fixture',true);
            CREATE TABLE identity_document_types (id bigint PRIMARY KEY,country_code char(2),name text,is_active boolean,UNIQUE(country_code,id));
            CREATE TABLE identity_document_type_translations (document_type_id bigint, locale_code text, display_name text, deleted_at timestamptz);
            INSERT INTO identity_document_types VALUES (1,'AF','Fixture',true);
            CREATE TABLE audit_logs (id char(26) PRIMARY KEY, occurred_at timestamptz, actor_id bigint, action text, entity_type text,
                entity_id text, clinic_id bigint, result text, source text, scope text, integrity_hash char(64));
            CREATE TABLE audit_log_changes (audit_log_id char(26) REFERENCES audit_logs, field text, old_value text, new_value text, integrity_hash char(64));
            SQL);
        foreach (self::GRANTS as $i => $code) {
            DB::table('permissions')->insert(['id' => $i + 1, 'code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => 1, 'permission_id' => $i + 1]);
        }
    }
}

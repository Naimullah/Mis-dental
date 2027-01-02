<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Examinations\Examination;
use App\Models\Patients\PatientDocument;
use App\Models\Permissions\Permission as P;
use App\Services\Audit\AuditTrail;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Factories\Patients\PatientDocumentFactory;
use Database\Seeders\Patients\DemoPatientDocumentSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

final class PatientDocumentTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [
        P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_EXAMINATIONS, P::VIEW_TREATMENT_SESSIONS,
        P::VIEW_CLINICAL_PATIENT_DOCUMENTS, P::CREATE_CLINICAL_PATIENT_DOCUMENTS, P::UPDATE_CLINICAL_PATIENT_DOCUMENTS,
        P::DOWNLOAD_CLINICAL_PATIENT_DOCUMENTS, P::DOWNLOAD_HISTORICAL_CLINICAL_PATIENT_DOCUMENTS,
    ];

    private const DISK = 'patient-documents';
    private const REASON = ['reason' => 'wrong_file'];

    private function context(): array
    {
        Storage::fake(self::DISK);
        [$f, $actor] = $this->setupBranch();

        return [$f, $actor, "/clinics/51/branches/{$f['branch']}/patients/{$f['patient']}/clinical-documents"];
    }

    private function data(): array
    {
        return ['document_type' => 'radiograph', 'captured_at' => '2026-01-03 04:00:00',
            'file' => UploadedFile::fake()->createWithContent('private-original.png', base64_decode(PatientDocumentFactory::PNG))];
    }

    private function links(array $source): array
    {
        $exam = Examination::factory()->forBranch($source['clinic'], $source['branch'])->create([
            'patient_id' => $source['patient'], 'dentist_id' => $source['dentist'], 'created_by' => $source['user']]);
        $session = DB::table('treatment_sessions')->insertGetId(['clinic_id' => $source['clinic'], 'branch_id' => $source['branch'],
            'patient_id' => $source['patient'], 'dentist_id' => $source['dentist'], 'status' => 'planned', 'created_by' => $source['user'],
            'created_at' => now(), 'updated_at' => now()]);

        return ['examination_id' => $exam->id, 'session_id' => $session];
    }

    public function test_index_preservation_empty_rollback_and_unexpected_schema(): void
    {
        $migration = require database_path('migrations/patients/2026_12_31_233000_create_patient_documents_table.php');
        $this->assertSame(['id', 'clinic_id', 'patient_id', 'branch_id', 'examination_id', 'session_id', 'document_type', 'storage_key',
            'original_name', 'mime_type', 'size_bytes', 'captured_at', 'sha256_hex', 'uploaded_by', 'created_at', 'status', 'content_locale_code'],
            Schema::getColumnListing('patient_documents'));
        $this->assertTrue(Schema::hasIndex('patient_documents', ['clinic_id', 'patient_id', 'branch_id', 'examination_id', 'session_id']));
        $this->assertTrue(Schema::hasIndex('patient_identity_documents', 'patient_identity_documents_clinic_patient'));
        $migration->down();
        $this->assertTrue(Schema::hasIndex('patient_identity_documents', 'patient_documents'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('patient_identity_documents', ['clinic_id', 'patient_id']));
        $migration->down();
        DB::statement('DROP INDEX patient_documents');
        DB::statement('CREATE INDEX patient_documents ON patient_identity_documents(patient_id)');
        try {
            $migration->up();
            $this->fail('Unexpected identity index was replaced.');
        } catch (RuntimeException) {
            $this->assertFalse(Schema::hasTable('patient_documents'));
            $this->assertTrue(Schema::hasIndex('patient_identity_documents', ['patient_id']));
        }
    }

    public function test_encrypted_upload_private_listing_authorized_download_and_redacted_audit(): void
    {
        [$f, $actor, $url] = $this->context();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'documents');
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        $this->postJson($url, $this->data() + ['content_locale_code' => 'en'] + $this->links($f))->assertCreated()->assertExactJson(['id' => 1]);
        $row = PatientDocument::sole();
        $bytes = base64_decode(PatientDocumentFactory::PNG);
        $this->assertSame($actor->id, $row->uploaded_by);
        $this->assertSame('en', $row->content_locale_code);
        $this->assertSame(hash('sha256', $bytes), $row->sha256_hex);
        $this->assertSame(strlen($bytes), $row->size_bytes);
        $this->assertNotSame($bytes, Storage::disk(self::DISK)->get($row->storage_key));
        $this->getJson($url)->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('documents.0.original_name', 'private-original.png')
            ->assertJsonMissingPath('documents.0.storage_key')->assertJsonMissingPath('documents.0.sha256_hex');
        $this->postJson("$url/1/download")->assertOk()->assertContent($bytes)->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'attachment; filename="document-1.png"')->assertHeader('Cache-Control', 'no-store, private');
        $logs = AuditLog::where('entity_type', 'patient_document')->orderBy('id')->get();
        $this->assertSame(['patient_document.uploaded', 'patient_document.downloaded'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        foreach ([$row->storage_key, $row->sha256_hex, $row->original_name] as $private) {
            $this->assertStringNotContainsString($private, $logs->toJson().$row->toJson().DB::table('audit_log_changes')->get()->toJson());
        }
        $this->assertDatabaseHas('patient_access_events', ['patient_id' => $f['patient']]);
    }

    public function test_named_corrections_are_terminal_audited_and_retain_original_bytes(): void
    {
        [$f, , $url] = $this->context();
        $this->postJson($url, $this->data())->assertCreated();
        $this->postJson("$url/1/supersede", $this->data())->assertJsonValidationErrors('reason');
        $this->postJson("$url/1/supersede", $this->data() + self::REASON)->assertCreated()->assertJsonPath('id', 2);
        $this->assertDatabaseHas('patient_documents', ['id' => 1, 'status' => 'superseded']);
        $this->assertDatabaseHas('patient_documents', ['id' => 2, 'status' => 'active']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'replacement_id', 'new_value' => '2']);
        $this->patchJson("$url/2/mark-error", ['reason' => 'free text'])->assertJsonValidationErrors('reason');
        $this->patchJson("$url/2/mark-error", self::REASON)->assertOk();
        $this->assertDatabaseHas('patient_documents', ['id' => 2, 'status' => 'entered_in_error']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_document.entered_in_error']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reason_code', 'new_value' => 'wrong_file']);
        foreach ([1, 2] as $id) {
            $this->postJson("$url/$id/supersede", $this->data() + self::REASON)->assertJsonValidationErrors('status');
            $this->patchJson("$url/$id/mark-error", self::REASON)->assertJsonValidationErrors('status');
            $this->postJson("$url/$id/download")->assertOk();
        }
        $viewer = $this->staff($f, false, array_diff(self::ALL, [P::DOWNLOAD_HISTORICAL_CLINICAL_PATIENT_DOCUMENTS]));
        $this->actingAs($viewer)->getJson($url)->assertJsonCount(2, 'documents');
        $this->postJson("$url/1/download")->assertForbidden();
        $this->postJson("$url/2/download")->assertForbidden();
        $this->assertCount(2, Storage::disk(self::DISK)->allFiles());
        $this->rejected(fn () => DB::table('patient_documents')->update(['status' => 'active']));
    }

    public function test_cross_clinic_branch_patient_and_source_references_fail(): void
    {
        [$f, $actor, $url] = $this->context();
        $other = $this->fixture(52, true);
        $this->postJson($url, $this->data())->assertCreated();
        foreach ([$other, ['patient' => $f['patient2']] + $f] as $source) {
            foreach ($this->links($source) as $field => $id) {
                $this->postJson($url, $this->data() + [$field => $id])->assertJsonValidationErrors($field);
                $this->rejected(fn () => PatientDocument::factory()->forPatient(51, $f['branch'], $f['patient'], $actor->id)->create([$field => $id]));
            }
        }
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $foreign = $this->staff($other);
        foreach ([$foreign, $this->staff(['branch' => $branch] + $f)] as $outsider) {
            $this->actingAs($outsider)->getJson($url)->assertForbidden();
            $this->postJson($url, $this->data())->assertForbidden();
            $this->patchJson("$url/1/mark-error", self::REASON)->assertForbidden();
            $this->postJson("$url/1/download")->assertForbidden();
        }
        $foreignUrl = "/clinics/52/branches/{$other['branch']}/patients/{$other['patient']}/clinical-documents";
        $this->actingAs($foreign)->getJson($foreignUrl)->assertJsonCount(0, 'documents');
        $this->postJson("$foreignUrl/1/download")->assertNotFound();
        $this->patchJson("$foreignUrl/1/mark-error", self::REASON)->assertNotFound();
        $otherPatient = dirname($url, 2)."/{$f['patient2']}/clinical-documents";
        $this->actingAs($actor)->postJson("$otherPatient/1/download")->assertNotFound();
        $this->assertDatabaseCount('patient_documents', 1);
    }

    public function test_invalid_uploads_spoofed_metadata_and_tampered_files_are_rejected(): void
    {
        [, , $url] = $this->context();
        foreach (['storage_key', 'sha256_hex', 'uploaded_by', 'branch_id', 'patient_id', 'status', 'clinic_id', 'original_name', 'size_bytes'] as $key) {
            $this->postJson($url, [$key => 'bad'] + $this->data())->assertUnprocessable();
        }
        foreach (['document_type' => 'bad', 'captured_at' => '2099-12-01 01:00:00', 'content_locale_code' => 'unknown'] as $key => $value) {
            $this->postJson($url, [$key => $value] + $this->data())->assertJsonValidationErrors($key);
        }
        foreach ([UploadedFile::fake()->createWithContent('bad.png', 'fake'), UploadedFile::fake()->create('huge.png', 10241),
            UploadedFile::fake()->createWithContent('text.pdf', "%PDF-1.4\n%%EOF"), UploadedFile::fake()->image('bad.exe')] as $file) {
            $this->postJson($url, ['file' => $file] + $this->data())->assertJsonValidationErrors('file');
        }
        $invalid = UploadedFile::fake()->createWithContent('invalid.pdf', "%PDF-1.4\n%%EOF");
        $this->postJson($url, ['file' => $invalid, 'document_type' => 'other'] + $this->data())->assertJsonValidationErrors('file');
        $this->assertCount(0, Storage::disk(self::DISK)->allFiles());
        $this->postJson($url, $this->data())->assertCreated();
        $key = PatientDocument::sole()->storage_key;
        Storage::disk(self::DISK)->put($key, 'damaged');
        $this->postJson("$url/1/download")->assertStatus(503)->assertDontSee($key);
        Storage::disk(self::DISK)->delete($key);
        $this->postJson("$url/1/download")->assertStatus(503)->assertDontSee($key);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'patient_document.downloaded']);
    }

    public function test_sql_retention_replacement_and_populated_rollback_guards(): void
    {
        [$f, $actor, $url] = $this->context();
        $this->postJson($url, $this->data())->assertCreated();
        $table = DB::table('patient_documents');
        foreach (['storage_key' => str_repeat('b', 64), 'status' => 'entered_in_error', 'patient_id' => $f['patient2'], 'original_name' => 'other.png'] as $key => $value) {
            $this->rejected(fn () => $table->update([$key => $value]));
        }
        $this->rejected(fn () => $table->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO patient_documents SELECT * FROM patient_documents'));
        foreach (['status' => 'superseded', 'sha256_hex' => 'bad', 'size_bytes' => -1, 'document_type' => 'unknown', 'clinic_id' => 52] as $key => $value) {
            $this->rejected(fn () => PatientDocument::factory()->forPatient(51, $f['branch'], $f['patient'], $actor->id)->create([$key => $value]));
        }
        $this->expectException(RuntimeException::class);
        (require database_path('migrations/patients/2026_12_31_233000_create_patient_documents_table.php'))->down();
    }

    public function test_audit_failure_rolls_back_replacement_and_removes_only_new_blob(): void
    {
        [, , $url] = $this->context();
        $this->postJson($url, $this->data())->assertCreated();
        $key = PatientDocument::sole()->storage_key;
        DB::statement("CREATE TRIGGER fail_document BEFORE INSERT ON audit_logs WHEN NEW.action IN ('patient_document.superseded','patient_document.downloaded') BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $this->postJson("$url/1/supersede", $this->data() + self::REASON)->assertStatus(500)->assertDontSee('private-original');
        $this->assertSame([$key], Storage::disk(self::DISK)->allFiles());
        $this->assertDatabaseHas('patient_documents', ['id' => 1, 'status' => 'active']);
        $this->assertDatabaseCount('patient_documents', 1);
        $this->postJson("$url/1/download")->assertStatus(500)->assertDontSee($key);
    }

    public function test_profile_navigation_page_and_distinct_grants(): void
    {
        [$f, $actor, $url] = $this->context();
        $this->get(dirname($url))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('clinicalDocumentsUrl', $url));
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/patients/clinical-documents')
            ->where('initial.can.upload', true)->where('initial.can.supersede', true)->where('initial.can.history', true));
        $links = $this->links($f);
        $this->postJson($url, $this->data() + $links)->assertCreated();
        $this->postJson($url, $this->data())->assertCreated();
        $identity = [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_DOCUMENTS, P::CREATE_PATIENT_DOCUMENTS, P::UPDATE_PATIENT_DOCUMENTS];
        $this->actingAs($this->staff($f, false, $identity))->getJson($url)->assertForbidden();
        $this->get($url)->assertForbidden()->assertInertia(fn ($p) => $p->component('errors/forbidden'));
        $this->postJson($url, $this->data())->assertForbidden();
        foreach ([P::VIEW_EXAMINATIONS, P::VIEW_TREATMENT_SESSIONS] as $missing) {
            $viewer = $this->staff($f, false, array_diff(self::ALL, [$missing]));
            $this->actingAs($viewer)->getJson($url)->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.id', 2);
            $this->postJson("$url/1/download")->assertNotFound();
            $this->postJson($url, $links + $this->data())->assertForbidden();
        }
        foreach ([P::UPDATE_CLINICAL_PATIENT_DOCUMENTS, P::CREATE_CLINICAL_PATIENT_DOCUMENTS] as $missing) {
            $viewer = $this->staff($f, false, array_diff(self::ALL, [$missing]));
            $this->actingAs($viewer)->postJson("$url/2/supersede", self::REASON + $this->data())->assertForbidden();
        }
        $this->postJson($url, $this->data())->assertForbidden();
        $this->actingAs($this->staff($f, false, array_diff(self::ALL, [P::DOWNLOAD_CLINICAL_PATIENT_DOCUMENTS])))
            ->postJson("$url/2/download")->assertForbidden();
        $this->actingAs($this->staff($f, false, array_diff(self::ALL, [P::VIEW_SENSITIVE_PATIENT_DATA])))->getJson($url)->assertForbidden();
        DB::table('roles')->insert(['code' => 'clinical_docs', 'name' => 'Fixture', 'scope' => 'clinic', 'is_system' => true]);
        config(['role-permission-matrix' => ['clinical_docs' => ['clinic.*']]]);
        $plan = app(RolePermissionMatrixSync::class)->sync(false, false);
        foreach (['view', 'create', 'update', 'download', 'download_historical'] as $action) {
            $this->assertNotContains('clinical_docs:clinic.patient_documents.'.$action, $plan['add']);
        }
    }

    public function test_jpeg_and_pdf_at_size_boundary_and_integrity_mismatch(): void
    {
        [, , $url] = $this->context();
        $this->postJson($url, ['file' => UploadedFile::fake()->image('photo.jpeg', 30, 30)] + $this->data())->assertCreated();
        $this->postJson("$url/1/download")->assertHeader('Content-Type', 'image/jpeg');
        $head = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $head .= "2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n";
        $tail = "xref\n0 3\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \ntrailer\n<< /Size 3 /Root 1 0 R >>\nstartxref\n";
        $offset = 10485760 - strlen($tail."00000000\n%%EOF");
        $pdf = str_pad($head, $offset, ' ').$tail.$offset."\n%%EOF";
        $this->assertSame(10485760, strlen($pdf));
        $this->postJson($url, ['document_type' => 'lab_report', 'file' => UploadedFile::fake()->createWithContent('report.pdf', $pdf)] + $this->data())
            ->assertCreated();
        $this->postJson("$url/2/download")->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertContent($pdf);
        $disk = Storage::disk(self::DISK);
        $keys = PatientDocument::orderBy('id')->pluck('storage_key');
        $disk->put($keys[0], $disk->get($keys[1]));
        $this->postJson("$url/1/download")->assertStatus(503);
    }

    public function test_demo_seed_requires_synthetic_parent_and_is_idempotent(): void
    {
        $this->context();
        $this->seed(DemoPatientDocumentSeeder::class);
        $this->assertDatabaseCount('patient_documents', 0);
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientDocumentSeeder::class);
        $this->seed(DemoPatientDocumentSeeder::class);
        $this->assertDatabaseCount('patient_documents', 1);
        $this->assertCount(1, Storage::disk(self::DISK)->allFiles());
    }
}

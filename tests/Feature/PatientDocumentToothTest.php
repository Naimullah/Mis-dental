<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Patients\PatientDocument;
use App\Models\Patients\PatientDocumentTooth;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Factories\Patients\PatientDocumentFactory;
use Database\Seeders\Patients\DemoPatientDocumentSeeder;
use Database\Seeders\Patients\DemoPatientDocumentToothSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

final class PatientDocumentToothTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [
        P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA,
        P::VIEW_CLINICAL_PATIENT_DOCUMENTS, P::CREATE_CLINICAL_PATIENT_DOCUMENTS, P::UPDATE_CLINICAL_PATIENT_DOCUMENTS,
        P::VIEW_PATIENT_DOCUMENT_TEETH, P::CREATE_PATIENT_DOCUMENT_TEETH, P::UPDATE_PATIENT_DOCUMENT_TEETH,
    ];

    private const REASON = ['reason' => 'wrong_file'];

    /** @return array{array<string, int>, User, string, list<int>} */
    private function context(): array
    {
        Storage::fake('patient-documents');
        [$f, $actor] = $this->setupBranch();
        $teeth = array_values(DB::table('teeth')->whereIn('tooth_code', ['11', '12', '55'])->orderBy('tooth_code')->pluck('id')
            ->map(static fn ($id): int => (int) $id)->all());
        $this->assertCount(3, $teeth);

        return [$f, $actor, "/clinics/51/branches/{$f['branch']}/patients/{$f['patient']}/clinical-documents", $teeth];
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return ['document_type' => 'radiograph', 'captured_at' => '2026-01-03 04:00:00',
            'file' => UploadedFile::fake()->createWithContent('private-original.png', base64_decode(PatientDocumentFactory::PNG))];
    }

    /** @return list<int> */
    private function links(int $document): array
    {
        return array_values(DB::table('patient_document_teeth')->where('document_id', $document)->orderBy('tooth_id')->pluck('tooth_id')
            ->map(static fn ($id): int => (int) $id)->all());
    }

    public function test_valid_create_succeeds_and_is_audited(): void
    {
        [, $actor, $url, [$a, $b]] = $this->context();
        $this->postJson($url, $this->data() + ['tooth_ids' => [$b, $a]])->assertCreated()->assertExactJson(['id' => 1]);
        $this->assertSame([$a, $b], $this->links(1));
        $this->assertDatabaseHas('patient_document_teeth', ['document_id' => 1, 'tooth_id' => $a, 'clinic_id' => 51, 'created_by' => $actor->id]);
        $logs = AuditLog::where('action', 'patient_document_tooth.added')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertSame(2, DB::table('audit_log_changes')->where('field', 'tooth_id')->count());
        $this->getJson($url)->assertJsonPath('documents.0.teeth.0.display_code', '11')->assertJsonPath('documents.0.teeth.1.display_code', '12')
            ->assertJsonPath('can.teeth', true)->assertJsonPath('can.teeth_create', true);
    }

    public function test_teeth_are_optional_and_can_be_added_but_never_removed(): void
    {
        [, , $url, [$a, $b]] = $this->context();
        $this->postJson($url, $this->data())->assertCreated();
        $this->assertSame([], $this->links(1));
        $this->patchJson("$url/1/teeth", ['tooth_ids' => [$a]])->assertOk();
        $this->patchJson("$url/1/teeth", ['tooth_ids' => [$a, $b]])->assertOk();
        $this->assertSame([$a, $b], $this->links(1));
        $this->assertSame(2, AuditLog::where('action', 'patient_document_tooth.added')->count());
        $this->patchJson("$url/1/teeth", ['tooth_ids' => [$a]])->assertJsonValidationErrors('tooth_ids');
        $this->patchJson("$url/1/teeth", [])->assertJsonValidationErrors('tooth_ids');
        $this->patchJson("$url/1/teeth", ['tooth_ids' => [$a], 'reason' => 'wrong_file'])->assertUnprocessable();
        $this->deleteJson("$url/1/teeth")->assertStatus(405);
    }

    public function test_invalid_teeth_store_nothing(): void
    {
        [, , $url, [$a]] = $this->context();
        foreach ([[999999], [$a, $a], ['x'], 'x'] as $value) {
            $this->postJson($url, $this->data() + ['tooth_ids' => $value])->assertUnprocessable();
        }
        $this->assertDatabaseCount('patient_documents', 0);
        $this->assertDatabaseCount('patient_document_teeth', 0);
        $this->assertCount(0, Storage::disk('patient-documents')->allFiles());
    }

    public function test_supersede_takes_the_chosen_teeth_and_closed_documents_refuse_more(): void
    {
        [$f, , $url, [$a, $b]] = $this->context();
        $this->postJson($url, $this->data() + ['tooth_ids' => [$a]])->assertCreated();
        $this->postJson("$url/1/supersede", $this->data() + self::REASON + ['tooth_ids' => [$b]])->assertCreated();
        $this->assertSame([$a], $this->links(1));
        $this->assertSame([$b], $this->links(2));
        $this->patchJson("$url/1/teeth", ['tooth_ids' => [$b]])->assertJsonValidationErrors('status');

        // Without the tooth permission the replacement keeps the old teeth and cannot choose others.
        $plain = $this->staff($f, false, array_values(array_diff(self::ALL, [P::CREATE_PATIENT_DOCUMENT_TEETH])));
        $this->actingAs($plain)->postJson("$url/2/supersede", $this->data() + self::REASON + ['tooth_ids' => [$a]])->assertForbidden();
        $this->postJson("$url/2/supersede", $this->data() + self::REASON)->assertCreated();
        $this->assertSame([$b], $this->links(3));
        $this->patchJson("$url/3/mark-error", self::REASON)->assertOk();
        $this->assertDatabaseHas('patient_document_teeth', ['document_id' => 3, 'tooth_id' => $b]);
    }

    public function test_each_permission_and_scope_is_enforced(): void
    {
        [$f, $actor, $url, [$a, $b]] = $this->context();
        $this->postJson($url, $this->data() + ['tooth_ids' => [$a]])->assertCreated();

        $blind = $this->staff($f, false, array_values(array_diff(self::ALL, [P::VIEW_PATIENT_DOCUMENT_TEETH])));
        $this->actingAs($blind)->getJson($url)->assertOk()->assertJsonPath('documents.0.teeth', [])->assertJsonPath('teeth', []);
        $this->postJson($url, $this->data() + ['tooth_ids' => [$a]])->assertForbidden();
        $this->patchJson("$url/1/teeth", ['tooth_ids' => [$b]])->assertForbidden();

        foreach ([P::CREATE_PATIENT_DOCUMENT_TEETH, P::CREATE_CLINICAL_PATIENT_DOCUMENTS] as $missing) {
            $this->actingAs($this->staff($f, false, array_values(array_diff(self::ALL, [$missing]))))
                ->postJson($url, $this->data() + ['tooth_ids' => [$a]])->assertForbidden();
        }
        foreach ([P::UPDATE_PATIENT_DOCUMENT_TEETH, P::UPDATE_CLINICAL_PATIENT_DOCUMENTS, P::VIEW_CLINICAL_PATIENT_DOCUMENTS] as $missing) {
            $this->actingAs($this->staff($f, false, array_values(array_diff(self::ALL, [$missing]))))
                ->patchJson("$url/1/teeth", ['tooth_ids' => [$b]])->assertForbidden();
        }

        $other = $this->fixture(52, true);
        $this->actingAs($this->staff($other))->patchJson("$url/1/teeth", ['tooth_ids' => [$b]])->assertForbidden();
        $this->patchJson("/clinics/52/branches/{$other['branch']}/patients/{$other['patient']}/clinical-documents/1/teeth", ['tooth_ids' => [$b]])
            ->assertNotFound();
        $this->actingAs($actor)->patchJson(dirname($url, 2)."/{$f['patient2']}/clinical-documents/1/teeth", ['tooth_ids' => [$b]])->assertNotFound();
        $this->assertSame([$a], $this->links(1));
    }

    public function test_role_wildcards_do_not_grant_document_teeth(): void
    {
        $this->context();
        DB::table('roles')->insert(['code' => 'doc_teeth', 'name' => 'Fixture', 'scope' => 'clinic', 'is_system' => true]);
        config(['role-permission-matrix' => ['doc_teeth' => ['clinic.*']]]);
        $plan = app(RolePermissionMatrixSync::class)->sync(false, false);
        foreach (['view', 'create', 'update'] as $action) {
            $this->assertNotContains('doc_teeth:clinic.patient_document_teeth.'.$action, $plan['add']);
        }
    }

    public function test_database_keeps_links_inside_their_clinic_and_unchanged(): void
    {
        [$f, $actor, $url, [$a, $b]] = $this->context();
        $this->postJson($url, $this->data() + ['tooth_ids' => [$a]])->assertCreated();
        $table = DB::table('patient_document_teeth');
        $state = ['clinic_id' => 51, 'document_id' => 1, 'tooth_id' => $b, 'created_by' => $actor->id];
        $this->rejected(fn () => $table->update(['tooth_id' => $b]));
        $this->rejected(fn () => $table->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO patient_document_teeth SELECT * FROM patient_document_teeth'));
        $this->fixture(52, true);
        foreach ([['clinic_id' => 52], ['document_id' => 99], ['tooth_id' => 999999], ['created_by' => 999999], ['created_at' => 'soon']] as $bad) {
            $this->rejected(fn () => PatientDocumentTooth::factory()->state($bad + $state)->create());
        }
        PatientDocumentTooth::factory()->state($state)->create();
        $this->assertSame([$a, $b], $this->links(1));
        $this->patchJson("$url/1/mark-error", self::REASON)->assertOk();
        $this->rejected(fn () => PatientDocumentTooth::factory()
            ->state(['tooth_id' => DB::table('teeth')->where('tooth_code', '55')->value('id')] + $state)->create());
        $this->assertSame(1, PatientDocument::count());

        $this->expectException(RuntimeException::class);
        (require database_path('migrations/patients/2026_12_31_234000_create_patient_document_teeth_table.php'))->down();
    }

    public function test_migration_rolls_back_when_empty_and_reapplies(): void
    {
        $migration = require database_path('migrations/patients/2026_12_31_234000_create_patient_document_teeth_table.php');
        $this->assertSame(['document_id', 'tooth_id', 'clinic_id', 'created_by', 'created_at'], Schema::getColumnListing('patient_document_teeth'));
        $migration->down();
        $this->assertFalse(Schema::hasTable('patient_document_teeth'));
        $this->assertFalse(Schema::hasIndex('patient_documents', 'patient_documents_clinic_id'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('patient_documents', 'patient_documents_clinic_id'));
        $this->assertTrue(Schema::hasTable('patient_document_teeth'));
    }

    public function test_audit_failure_rolls_back_the_upload_its_teeth_and_file(): void
    {
        [, , $url, [$a]] = $this->context();
        DB::statement("CREATE TRIGGER fail_tooth BEFORE INSERT ON audit_logs WHEN NEW.action = 'patient_document_tooth.added' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $this->postJson($url, $this->data() + ['tooth_ids' => [$a]])->assertStatus(500);
        $this->assertDatabaseCount('patient_documents', 0);
        $this->assertDatabaseCount('patient_document_teeth', 0);
        $this->assertCount(0, Storage::disk('patient-documents')->allFiles());
    }

    public function test_demo_seed_tags_the_synthetic_document_once(): void
    {
        $this->context();
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientDocumentSeeder::class);
        $this->seed(DemoPatientDocumentToothSeeder::class);
        $this->seed(DemoPatientDocumentToothSeeder::class);
        $this->assertDatabaseCount('patient_document_teeth', 1);
    }
}

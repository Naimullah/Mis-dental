<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Examinations\Examination;
use App\Models\Permissions\Permission;
use App\Models\Prescriptions\Prescription;
use App\Services\Audit\AuditTrail;
use App\Services\Prescriptions\PrescriptionEvidence;
use App\Services\Prescriptions\PrescriptionSafety;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Seeders\Prescriptions\DemoPrescriptionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class PrescriptionTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_PRESCRIPTIONS, Permission::VIEW_SENSITIVE_PATIENT_DATA,
        Permission::CREATE_PRESCRIPTIONS, Permission::UPDATE_PRESCRIPTIONS, Permission::SIGN_PRESCRIPTIONS,
        Permission::CANCEL_PRESCRIPTIONS, Permission::PRINT_PRESCRIPTIONS, Permission::VIEW_EXAMINATIONS,
        Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_PATIENT_MEDICATIONS, Permission::VIEW_PATIENT_ALLERGIES,
        Permission::VIEW_PRESCRIPTION_ITEMS, Permission::VIEW_PRESCRIPTION_SAFETY_REVIEWS];

    public function test_schema_replay_factory_and_sql_protections(): void
    {
        $migration = require database_path('migrations/prescriptions/2026_12_31_230000_create_prescriptions_table.php');
        $migration->down();
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'patient_id', 'dentist_id', 'examination_id', 'session_id',
            'prescription_no', 'status', 'prescribed_at', 'signed_at', 'signed_by', 'notes', 'authored_locale_code'], Schema::getColumnListing('prescriptions'));
        $this->assertTrue(Schema::hasIndex('prescriptions', ['clinic_id', 'prescription_no'], 'unique'));
        $this->assertTrue(Schema::hasIndex('prescriptions', ['clinic_id', 'branch_id', 'patient_id', 'dentist_id', 'examination_id']));
        [$f, $actor] = $this->setupBranch();
        $row = Prescription::factory()->forPatient(51, $f['branch'], $f['patient'], $f['dentist'])->create();
        $table = DB::table('prescriptions');
        $this->rejected(fn () => $table->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO prescriptions SELECT * FROM prescriptions'));
        foreach ([['clinic_id' => 52], ['patient_id' => $f['patient2']], ['status' => 'issued'], ['signed_by' => $actor->id],
            ['prescription_no' => 'CHANGED'], ['signed_at' => now()], ['status' => 'signed', 'signed_by' => $actor->id, 'signed_at' => now()],
            ['status' => 'cancelled', 'notes' => 'changed'], ['prescribed_at' => 'invalid'], ['authored_locale_code' => 'bad']] as $fields) {
            $this->rejected(fn () => $table->update($fields));
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_draft_creation_detail_update_audit_and_no_plaintext_disclosure(): void
    {
        [$f, $actor, $url, $draft] = $this->setupBranch();
        $id = $this->postJson($url, $draft)->assertCreated()->assertJsonPath('status', 'draft')->json('id');
        $path = "$url/$id";
        $row = Prescription::sole();
        $this->assertSame('RX-42', $row->prescription_no);
        $this->assertArrayNotHasKey('notes', $row->toArray());
        $this->assertStringNotContainsString('Private', $row->getRawOriginal('notes'));
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.0.notes')->assertDontSee('Private');
        $this->getJson($path)->assertOk()->assertJsonPath('notes', $draft['notes'])->assertHeader('Cache-Control', 'no-store, private');
        $version = $this->version($path);
        $changes = ['dentist_id' => $f['dentist'], 'prescribed_at' => '2026-01-04 11:00:00', 'notes' => 'New private text'];
        $this->putJson($path, $version + $changes)->assertOk();
        $this->getJson($path)->assertJsonPath('notes', 'New private text');
        $this->putJson($path, $version + $changes)->assertJsonValidationErrors('version');
        $this->assertDatabaseHas('patient_access_events', ['patient_id' => $f['patient'], 'user_id' => $actor->id]);
        $logs = AuditLog::where('entity_type', 'prescription')->orderBy('id')->get();
        $this->assertSame(['prescription.created', 'prescription.updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertStringNotContainsString('private', strtolower(json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()], JSON_THROW_ON_ERROR)));
    }

    public function test_sources_are_optional_and_both_must_match_branch_patient_and_dentist(): void
    {
        [$f, $actor, $url, $draft] = $this->setupBranch();
        $other = $this->fixture(52, true);
        foreach ([$f, $other] as $source) {
            $exam = Examination::factory()->forBranch($source['clinic'], $source['branch'])->create([
                'patient_id' => $source['patient'], 'dentist_id' => $source['dentist'], 'created_by' => $source['user']]);
            $session = DB::table('treatment_sessions')->insertGetId(['clinic_id' => $source['clinic'], 'branch_id' => $source['branch'],
                'patient_id' => $source['patient'], 'dentist_id' => $source['dentist'], 'status' => 'planned', 'created_by' => $source['user'],
                'created_at' => now(), 'updated_at' => now()]);
            $links[$source['clinic']] = ['examination_id' => $exam->id, 'session_id' => $session];
        }
        $this->getJson($url.'/options?q=000001')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $f['patient']);
        $this->getJson($url."/options?patient_id={$f['patient']}&dentist_id={$f['dentist']}")
            ->assertJsonCount(1, 'examination')->assertJsonCount(1, 'session');
        foreach (['examination_id', 'session_id'] as $field) {
            $this->postJson($url, [$field => $links[52][$field]] + $draft)->assertJsonValidationErrors($field);
            $this->postJson($url, [$field => $links[51][$field], 'patient_id' => $f['patient2']] + $draft)->assertJsonValidationErrors($field);
        }
        $this->postJson($url, $links[51] + $draft)->assertCreated();
        $this->rejected(fn () => DB::table('prescriptions')->update($links[52]));
        DB::table('treatment_sessions')->where('id', $links[51]['session_id'])->update(['status' => 'cancelled']);
        $this->postJson($url, ['prescription_no' => 'RX-2'] + $links[51] + $draft)->assertJsonValidationErrors('session_id');
    }

    public function test_draft_cancellation_retains_number_and_disallows_edit_delete_print_and_sign(): void
    {
        [$f, , $url, $draft] = $this->setupBranch();
        $id = $this->postJson($url, $draft)->assertCreated()->json('id');
        $path = "$url/$id";
        $data = $this->version($path);
        $this->patchJson("$path/sign", $data)->assertJsonValidationErrors('prescription');
        $this->postJson("$path/print", $data)->assertJsonValidationErrors('status');
        $this->patchJson("$path/cancel-signed", $data + ['reason' => 'duplicate'])->assertJsonValidationErrors('status');
        $this->patchJson("$path/cancel-draft", $data + ['reason' => 'free text'])->assertJsonValidationErrors('reason');
        $this->patchJson("$path/cancel-draft", $data + ['reason' => 'duplicate'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('prescriptions', ['status' => 'cancelled', 'signed_by' => null, 'signed_at' => null]);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reason_code', 'new_value' => 'duplicate']);
        $this->postJson($url, ['prescription_no' => 'RX-42'] + $draft)->assertJsonValidationErrors('prescription_no');
        $this->putJson($path, $data + ['dentist_id' => $f['dentist'], 'prescribed_at' => $draft['prescribed_at']])->assertJsonValidationErrors('status');
        $this->patchJson("$path/sign", $data)->assertJsonValidationErrors('status');
        $this->deleteJson($path)->assertStatus(405);
        $this->rejected(fn () => DB::table('prescriptions')->update(['status' => 'draft']));
    }

    public function test_branch_tenant_and_sensitive_data_boundaries(): void
    {
        [$f, $actor, $url, $draft] = $this->setupBranch();
        $other = $this->fixture(52, true);
        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $id = $this->postJson($url, $draft)->assertCreated()->json('id');
        $path = "$url/$id";
        $token = $this->version($path);
        foreach (['patient_id' => 'patient', 'dentist_id' => 'dentist'] as $field => $key) {
            $this->postJson($url, ['prescription_no' => 'RX-2', $field => $other[$key]] + $draft)->assertJsonValidationErrors($field);
        }
        $foreign = $this->staff($other, true);
        foreach ([$foreign, $this->staff(['branch' => $second] + $f), $this->staff($f, false, [])] as $outsider) {
            $this->actingAs($outsider)->getJson($url)->assertForbidden();
            $this->getJson($path)->assertForbidden();
            $this->putJson($path, $token)->assertForbidden();
            $this->patchJson("$path/cancel-draft", $token)->assertForbidden();
        }
        $this->get($url)->assertForbidden()->assertInertia(fn ($p) => $p->component('errors/forbidden'));
        $this->actingAs($this->staff($f, false, array_slice(self::ALL, 0, 2)))->getJson($url)->assertOk();
        $this->getJson($path)->assertForbidden();
        $this->postJson($url, $draft)->assertForbidden();
        $otherUrl = "/clinics/52/branches/{$other['branch']}/prescriptions";
        $this->actingAs($foreign)->getJson("$otherUrl/$id")->assertNotFound();
        $this->getJson($otherUrl)->assertJsonPath('total', 0);
        $this->patchJson("$otherUrl/$id/cancel-draft", $token + ['reason' => 'duplicate'])->assertNotFound();
        $this->postJson($otherUrl, ['patient_id' => $other['patient'], 'dentist_id' => $other['dentist']] + $draft)->assertCreated();
    }

    public function test_unicode_numbers_are_preserved_and_normalized_within_a_clinic(): void
    {
        [, , $url, $draft] = $this->setupBranch();
        $this->postJson($url, ['prescription_no' => ' rx-۱۲۳ '] + $draft)->assertCreated();
        $this->assertSame('RX-۱۲۳', Prescription::sole()->prescription_no);
        $this->postJson($url, ['prescription_no' => 'RX-۱۲۳'] + $draft)->assertJsonValidationErrors('prescription_no');
        $this->postJson($url, ['prescription_no' => "RX-\u{202E}12"] + $draft)->assertJsonValidationErrors('prescription_no');
    }

    public function test_untrusted_fields_cannot_enable_signing_or_bypass_validation(): void
    {
        [, , $url, $draft] = $this->setupBranch();
        foreach (['status', 'signed_by', 'signed_at', 'clinic_id', 'branch_id', 'reviewed', 'items'] as $key) {
            $this->postJson($url, [$key => 1] + $draft)->assertUnprocessable();
        }
        foreach (['authored_locale_code' => 'ZZ', 'notes' => str_repeat('x', 5001), 'prescription_no' => str_repeat('A', 41),
            'prescribed_at' => '2050-01-01 10:00:00'] as $key => $value) {
            $this->postJson($url, [$key => $value] + $draft)->assertJsonValidationErrors($key);
        }
        $this->assertDatabaseCount('prescriptions', 0);
    }

    public function test_sign_and_print_require_verified_content_and_cancellation_preserves_the_signature(): void
    {
        [$f, $actor, $url, $draft] = $this->setupBranch();
        $provider = new class extends PrescriptionEvidence
        {
            public array $lines = [];
            public ?array $decision = null;

            public function available(): bool
            {
                return true;
            }

            public function items(Prescription $prescription): array
            {
                return $this->lines;
            }

            public function review(Prescription $prescription): ?array
            {
                return $this->decision;
            }
        };
        $this->app->instance(PrescriptionEvidence::class, $provider);
        $id = $this->postJson($url, $draft)->assertCreated()->json('id');
        $path = "$url/$id";
        $token = $this->version($path);
        $this->patchJson("$path/sign", $token)->assertJsonValidationErrors('prescription');
        $provider->lines = [['medicine_name_snapshot' => 'Synthetic item', 'dose' => '1 unit', 'frequency' => 'Fixture schedule',
            'strength' => '1 unit', 'duration' => '1 day', 'route' => 'Fixture', 'quantity' => '1.0000',
            'quantity_unit' => 'unit', 'instructions' => 'Fixture']];
        $this->patchJson("$path/sign", $token)->assertJsonValidationErrors('prescription');
        $fingerprint = fn () => app(PrescriptionSafety::class)->fingerprint(Prescription::sole(), $provider->lines);
        $provider->decision = ['reviewed_by' => $actor->id, 'reviewed_at' => now()->utc()->toDateTimeString(), 'blockers' => 1, 'fingerprint' => $fingerprint()];
        $this->patchJson("$path/sign", $token)->assertJsonValidationErrors('prescription');
        $provider->decision['blockers'] = 0;
        $context = ['clinic_id' => 51, 'patient_id' => $f['patient'], 'created_at' => now(), 'updated_at' => now()];
        DB::table('patient_allergies')->insert($context + ['substance_name' => 'Fixture', 'reaction' => 'Synthetic', 'severity' => 'mild']);
        $this->patchJson("$path/sign", $token)->assertJsonValidationErrors('prescription');
        $provider->decision['fingerprint'] = $fingerprint();
        DB::table('patient_medications')->insert($context + ['medication_name' => 'Fixture', 'dose_text' => 'Fixture', 'frequency_text' => 'Fixture',
            'started_on' => '2026-01-01', 'recorded_by' => $actor->id]);
        $this->patchJson("$path/sign", $token)->assertJsonValidationErrors('prescription');
        $provider->decision['fingerprint'] = $fingerprint();
        $provider->lines[0]['strength'] = '2 units';
        $this->patchJson("$path/sign", $token)->assertJsonValidationErrors('prescription');
        $provider->decision['fingerprint'] = $fingerprint();
        $staff = $this->staff($f);
        $this->actingAs($staff)->patchJson("$path/sign", $token)->assertForbidden();
        $this->actingAs($actor)->patchJson("$path/sign", $token)->assertOk()->assertJsonPath('status', 'signed');
        $signed = Prescription::sole();
        $this->assertSame($actor->id, $signed->signed_by);
        $this->assertNotNull($signed->signed_at);
        $this->rejected(fn () => DB::table('prescriptions')->update(['notes' => 'altered']));
        $this->rejected(fn () => DB::table('prescriptions')->update(['status' => 'cancelled', 'signed_by' => null, 'signed_at' => null]));
        $token = $this->version($path);
        $this->patchJson("$path/sign", $token)->assertJsonValidationErrors('status');
        $this->postJson("$path/print", $token)->assertOk()->assertJsonPath('items.0.medicine_name_snapshot', 'Synthetic item')
            ->assertJsonMissingPath('notes')->assertDontSee('Private')->assertHeader('Cache-Control', 'no-store, private');
        $provider->lines[0]['dose'] = 'Changed';
        $this->postJson("$path/print", $token)->assertJsonValidationErrors('prescription');
        $this->actingAs($staff)->patchJson("$path/cancel-signed", $token + ['reason' => 'replaced'])->assertForbidden();
        $this->actingAs($actor)->patchJson("$path/cancel-signed", $token + ['reason' => 'replaced'])->assertOk();
        $this->assertDatabaseHas('prescriptions', ['status' => 'cancelled', 'signed_at' => $signed->signed_at, 'signed_by' => $actor->id]);
        $this->postJson("$path/print", $token)->assertJsonValidationErrors('status');
        $this->assertSame(1, AuditLog::where('action', 'prescription.printed')->count());
        $this->assertStringNotContainsString('Synthetic item', json_encode(DB::table('audit_log_changes')->get(), JSON_THROW_ON_ERROR));
    }

    public function test_audit_failure_rolls_back_creation(): void
    {
        [, , $url, $draft] = $this->setupBranch();
        DB::statement("CREATE TRIGGER fail_rx BEFORE INSERT ON audit_logs WHEN NEW.action = 'prescription.created' BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->postJson($url, $draft)->assertStatus(500)->assertDontSee('Private');
        $this->assertDatabaseCount('prescriptions', 0);
    }

    public function test_workflow_and_synthetic_demo_are_scoped_and_grants_are_explicit(): void
    {
        [$f, , $url] = $this->setupBranch();
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPrescriptionSeeder::class);
        $this->seed(DemoPrescriptionSeeder::class);
        $this->assertDatabaseCount('prescriptions', 1);
        Prescription::factory()->count(10)->forPatient(51, $f['branch'], $f['patient2'], $f['dentist'])->create();
        $this->getJson($url.'?page=2&status=draft&sort=oldest')->assertJsonCount(1, 'data')->assertJsonPath('total', 11);
        $this->getJson($url.'?q=rx-001&sort=number')->assertJsonPath('total', 1);
        $this->getJson($url.'?q=PT-000002')->assertJsonPath('total', 10);
        $this->getJson($url.'?status=signed')->assertJsonPath('total', 0);
        $this->getJson($url.'?sort=bad')->assertJsonValidationErrors('sort');
        DB::table('roles')->insert(['code' => 'rx_test', 'name' => 'RX test', 'scope' => 'clinic', 'is_system' => true]);
        config(['role-permission-matrix' => ['rx_test' => ['clinic.prescriptions.*']]]);
        $this->assertSame([], app(RolePermissionMatrixSync::class)->sync(false, false)['add']);
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->component('clinic/prescriptions/index')
            ->where('prescriptionsUrl', $url)->where('evidenceAvailable', true)->where('can.create', true)->missing('prescriptions.data.0.notes'));
    }
}

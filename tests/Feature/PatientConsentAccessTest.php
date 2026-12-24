<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientConsent;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientConsentService;
use App\Services\Patients\PatientPortalIdentity;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PatientConsentAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Patient $patient;

    private ConsentTemplateVersion $version;

    private string $url;

    private const TEXT = 'Synthetic consent wording for isolated tests.';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(PermissionCatalog::class)->sync(true);
        $this->actor = User::factory()->create(['scope' => 'clinic']);
        Clinic::factory()->create(['id' => 41, 'status' => 'active']);
        DB::table('clinic_settings')->insert(['clinic_id' => 41, 'patient_portal_enabled' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 41, 'code' => 'MAIN', 'name' => 'Test']);
        $this->patient = Patient::factory()->registeredAt(ClinicBranch::findOrFail($branch), $this->actor, 'PT-000001')->create();
        $template = ConsentTemplate::factory()->create(['clinic_id' => 41, 'is_active' => true]);
        $key = ConsentTemplateVersion::storageKey(41, $template->id, 'en', 'V1');
        Storage::disk('local')->put($key, self::TEXT);
        $this->version = ConsentTemplateVersion::factory()->forTemplate($template)->create([
            'version_code' => 'V1', 'text_hash' => hash('sha256', self::TEXT), 'content_storage_key' => $key,
        ]);
        $this->url = '/portal/clinics/41/patients/'.$this->patient->id.'/consents';
    }

    private function verified(bool $readOnly = false, bool $isGuardian = false): void
    {
        $identity = new class($this->actor->id, $this->patient->id, $readOnly, $isGuardian) implements PatientPortalIdentity
        {
            public function __construct(private int $account, private int $patient, private bool $readOnly, private bool $isGuardian) {}

            public function permissions(User $actor, int $clinicId, int $patientId): array
            {
                if ($actor->id !== $this->account || $clinicId !== 41 || $patientId !== $this->patient) {
                    return [];
                }

                return $this->readOnly ? [Permission::VIEW_PATIENT_CONSENTS] : [
                    Permission::VIEW_PATIENT_CONSENTS, Permission::CREATE_PATIENT_CONSENTS,
                    Permission::UPDATE_PATIENT_CONSENTS, Permission::VOID_PATIENT_CONSENTS,
                ];
            }

            public function canSignAs(User $actor, int $clinicId, int $patientId, string $relationship, bool $guardian): bool
            {
                return $this->permissions($actor, $clinicId, $patientId) && $guardian === $this->isGuardian
                    && $relationship === ($this->isGuardian ? 'parent' : 'self');
            }
        };
        $this->app->instance(PatientPortalIdentity::class, $identity);
        $this->actingAs($this->actor);
    }

    /** @return array<string,mixed> */
    private function draft(): array
    {
        return ['template_version_id' => $this->version->id, 'signer_name' => 'Test Signer',
            'signer_relationship' => 'self', 'is_guardian' => false];
    }

    public function test_browser_history_has_scoped_choices_search_pagination_and_no_private_references(): void
    {
        $this->withoutVite();
        $this->verified();
        $foreign = ConsentTemplate::factory()->create(['is_active' => true]);
        ConsentTemplateVersion::factory()->forTemplate($foreign)->create();
        PatientConsent::factory()->forCapture($this->patient, $this->version, $this->actor)->count(11)->create();
        PatientConsent::factory()->forCapture($this->patient, $this->version, $this->actor)
            ->create(['consent_status' => 'given', 'given_at' => now(), 'evidence_storage_key' => 'private-test']);
        $this->get($this->url.'?q=TEST_&status=draft&dir=asc&per_page=10&page=2')
            ->assertOk()->assertInertia(fn ($page) => $page->component('portal/patient-consents/index')
            ->where('base', $this->url)->where('consents.total', 11)->where('consents.current_page', 2)
            ->has('consents.data', 1)->where('consents.data.0.editable', true)
            ->where('consents.data.0.code', $this->version->template->consent_code)
            ->has('versions', 1)->where('versions.0.id', $this->version->id)
            ->missing('versions.0.content_storage_key')->missing('consents.data.0.captured_by'));
        $this->get($this->url.'?q=V1&status=given')->assertDontSee('private-test')->assertInertia(fn ($page) => $page
            ->where('consents.total', 1)->where('consents.data.0.editable', false)->missing('consents.data.0.evidence_storage_key'));
        $this->verified(true);
        $this->get($this->url.'?q=NO_MATCH')->assertInertia(fn ($page) => $page->where('consents.total', 0)
            ->where('abilities.create', false)->where('abilities.update', false)->where('abilities.void', false)->has('versions', 0));
    }

    public function test_denied_browser_visits_and_writes_replace_the_portal_screen(): void
    {
        $this->withoutVite();
        $this->actingAs($this->actor)->get($this->url)->assertForbidden()
            ->assertInertia(fn ($page) => $page->component('portal/forbidden')->missing('consents'));
        $this->withHeader('X-Inertia', 'true')->post($this->url, $this->draft())
            ->assertForbidden()->assertJsonPath('component', 'portal/forbidden');
    }

    public function test_verified_directory_requires_exact_live_mapping_and_rechecks_revocation(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'portal-test-');
        config(['patient-portal.directory' => $path]);
        $entry = ['user_id' => $this->actor->id, 'clinic_id' => 41, 'patient_id' => $this->patient->id,
            'verified_at' => now()->subMinute()->timestamp, 'expires_at' => now()->addHour()->timestamp,
            'revoked' => false, 'guardian' => true, 'relationship' => 'parent',
            'permissions' => [Permission::VIEW_PATIENT_CONSENTS, Permission::CREATE_PATIENT_CONSENTS]];
        try {
            $this->actingAs($this->actor)->withoutVite();
            $this->getJson($this->url)->assertForbidden();
            file_put_contents($path, json_encode([$entry]));
            $this->get($this->url)->assertOk();
            $this->postJson($this->url, $this->draft())->assertForbidden();
            $this->postJson($this->url, ['is_guardian' => true, 'signer_relationship' => 'parent'] + $this->draft())->assertStatus(303);
            foreach ([['revoked' => true], ['patient_id' => 99999], ['clinic_id' => 42], ['user_id' => 99999], ['expires_at' => now()->timestamp]] as $override) {
                file_put_contents($path, json_encode([$override + $entry]));
                $this->getJson($this->url)->assertForbidden();
            }
        } finally {
            unlink($path);
        }
    }

    public function test_unmapped_accounts_are_denied_even_with_portal_enabled(): void
    {
        $this->getJson($this->url)->assertUnauthorized();
        $this->actingAs($this->actor)->getJson($this->url)->assertForbidden();
        $this->postJson($this->url, $this->draft())->assertForbidden();
        $this->patchJson($this->url.'/1/withdraw')->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(PatientConsentService::class)->change($this->actor, 41, $this->patient->id, 'create', null, $this->draft());
    }

    public function test_portal_flag_grants_and_account_binding_are_required(): void
    {
        $this->verified(true);
        $this->getJson($this->url)->assertOk();
        $this->postJson($this->url, $this->draft())->assertForbidden();
        $this->patchJson($this->url.'/1/void', ['reason' => 'duplicate'])->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->getJson($this->url)->assertForbidden();
        DB::table('clinic_settings')->where('clinic_id', 41)->update(['patient_portal_enabled' => false]);
        $this->actingAs($this->actor)->getJson($this->url)->assertForbidden();
    }

    public function test_rejects_foreign_clinic_version_patient_and_signer_substitution(): void
    {
        $this->verified();
        $foreign = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['is_active' => true]))->create();
        $this->getJson(str_replace('/41/', '/'.$foreign->clinic_id.'/', $this->url))->assertForbidden();
        $this->postJson($this->url, ['template_version_id' => $foreign->id] + $this->draft())->assertNotFound();
        $this->postJson($this->url, ['is_guardian' => true, 'signer_relationship' => 'guardian'] + $this->draft())->assertForbidden();
        $this->postJson($this->url, ['clinic_id' => 42, 'patient_id' => 2, 'captured_by' => 3,
            'given_at' => now(), 'consent_status' => 'given', 'signer_name' => "Bad\u{202E}"] + $this->draft())
            ->assertJsonValidationErrors(['clinic_id', 'patient_id', 'captured_by', 'given_at', 'consent_status', 'signer_name']);
        $other = Patient::factory()->registeredAt(ClinicBranch::findOrFail($this->patient->registered_at_branch_id),
            $this->actor, 'PT-000002')->create();
        $row = PatientConsent::factory()->forCapture($other, $this->version, $this->actor)->create();
        $this->getJson($this->url)->assertJsonPath('total', 0);
        $this->getJson($this->url.'/'.$row->id.'/wording')->assertNotFound();
        $this->patchJson($this->url.'/'.$row->id.'/void', ['reason' => 'duplicate'])->assertNotFound();
        $this->assertSame('draft', $row->refresh()->consent_status);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'patient_consent']);
    }

    public function test_review_confirmation_signing_and_withdrawal_preserve_original_wording_and_audit(): void
    {
        $this->verified();
        $this->postJson($this->url, $this->draft())->assertStatus(303);
        $row = PatientConsent::forClinic(41)->sole();
        $url = $this->url.'/'.$row->id;
        $preview = $this->getJson($url.'/wording')->assertOk()->assertJsonPath('text', self::TEXT)
            ->assertJsonPath('locale_code', 'en')->assertDontSee('content_storage_key')->json('confirmation');
        $this->putJson($url, ['signer_name' => 'Corrected', 'signer_relationship' => 'self', 'is_guardian' => false])->assertStatus(303);
        $this->patchJson($url.'/give', ['accepted' => true, 'confirmation' => $preview])->assertJsonValidationErrors('confirmation');
        $confirm = $this->getJson($url.'/wording')->json('confirmation');
        $this->patchJson($url.'/give', ['accepted' => false, 'confirmation' => $confirm])->assertJsonValidationErrors('accepted');
        $this->patchJson($url.'/give', ['accepted' => true, 'confirmation' => $confirm])->assertStatus(303);
        $this->assertSame('given', $row->refresh()->consent_status);
        $this->assertSame($this->actor->id, $row->captured_by);
        $this->assertNotNull($row->given_at);
        $this->patchJson($url.'/give', ['accepted' => true, 'confirmation' => $confirm])->assertJsonValidationErrors('consent');
        $this->version->template->update(['is_active' => false]);
        $this->getJson($url.'/wording')->assertJsonPath('text', self::TEXT)->assertJsonMissingPath('confirmation');
        $this->patchJson($url.'/withdraw')->assertStatus(303);
        $this->patchJson($url.'/withdraw')->assertJsonValidationErrors('consent');
        $this->assertNotNull($row->refresh()->withdrawn_at);
        $this->getJson($this->url.'?status=withdrawn')->assertJsonPath('data.0.template_version.locale_code', 'en')
            ->assertJsonPath('data.0.template_version.version_code', 'V1');
        $logs = AuditLog::where('entity_type', 'patient_consent')->get();
        $this->assertEqualsCanonicalizing(['patient_consent.created', 'patient_consent.updated',
            'patient_consent.given', 'patient_consent.withdrawn'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame(41, $log->clinic_id);
            $this->assertSame($this->actor->id, $log->actor_id);
            $this->assertSame((string) $row->id, $log->entity_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_guardian_authority_is_rechecked_when_signing_a_reviewed_draft(): void
    {
        $this->verified(isGuardian: true);
        $this->postJson($this->url, ['signer_relationship' => 'parent', 'is_guardian' => true] + $this->draft())
            ->assertStatus(303);
        $row = PatientConsent::forClinic(41)->sole();
        $url = $this->url.'/'.$row->id;
        $token = $this->getJson($url.'/wording')->assertJsonPath('is_guardian', true)
            ->assertJsonPath('signer_relationship', 'parent')->json('confirmation');
        $input = ['accepted' => true, 'confirmation' => $token];
        $this->verified(isGuardian: false);
        $this->patchJson($url.'/give', $input)->assertForbidden();
        $this->assertSame('draft', $row->refresh()->consent_status);
        $this->verified(isGuardian: true);
        $this->patchJson($url.'/give', $input)->assertStatus(303);
        $this->assertSame('given', $row->refresh()->consent_status);
        $this->assertTrue($row->is_guardian);
    }

    public function test_foreign_consent_cannot_be_read_changed_or_linked_through_either_clinic_url(): void
    {
        $this->verified();
        $otherActor = User::factory()->create(['scope' => 'clinic']);
        Clinic::factory()->create(['id' => 42, 'status' => 'active']);
        DB::table('clinic_settings')->insert(['clinic_id' => 42, 'patient_portal_enabled' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 42, 'code' => 'MAIN', 'name' => 'Other']);
        $otherPatient = Patient::factory()->registeredAt(ClinicBranch::findOrFail($branch), $otherActor, 'PT-000001')->create();
        $otherTemplate = ConsentTemplate::factory()->create(['clinic_id' => 42, 'is_active' => true]);
        $otherVersion = ConsentTemplateVersion::factory()->forTemplate($otherTemplate)->create();
        $foreign = PatientConsent::factory()->forCapture($otherPatient, $otherVersion, $otherActor)->create();
        $otherUrl = '/portal/clinics/42/patients/'.$otherPatient->id.'/consents';
        $this->getJson($otherUrl)->assertForbidden();
        $this->getJson($this->url)->assertOk()->assertJsonPath('total', 0);
        $this->postJson($this->url, ['template_version_id' => $otherVersion->id] + $this->draft())->assertNotFound();
        foreach ([$otherUrl => 403, $this->url => 404] as $base => $status) {
            $url = $base.'/'.$foreign->id;
            $this->getJson($url.'/wording')->assertStatus($status);
            $this->putJson($url, ['signer_name' => 'Other', 'signer_relationship' => 'self', 'is_guardian' => false])
                ->assertStatus($status);
            $this->patchJson($url.'/void', ['reason' => 'duplicate'])->assertStatus($status);
            $this->patchJson($url.'/withdraw')->assertStatus($status);
        }
        $this->assertSame('draft', $foreign->refresh()->consent_status);
        $this->assertSame('Synthetic Signer', $foreign->signer_name);
        $this->assertDatabaseCount('patient_consents', 1);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'patient_consent']);
    }

    public function test_original_wording_is_served_after_another_version_becomes_effective(): void
    {
        $this->verified();
        $this->postJson($this->url, $this->draft())->assertStatus(303);
        $row = PatientConsent::forClinic(41)->sole();
        $url = $this->url.'/'.$row->id;
        $token = $this->getJson($url.'/wording')->assertOk()->json('confirmation');
        $this->patchJson($url.'/give', ['accepted' => true, 'confirmation' => $token])->assertStatus(303);
        $signedAt = $row->refresh()->given_at;
        $nextDate = now()->utc()->addDays(2)->toDateString();
        $this->version->forceFill(['effective_to' => $nextDate])->save();
        $key = ConsentTemplateVersion::storageKey(41, $this->version->template_id, 'en', 'V2');
        Storage::disk('local')->put($key, 'Replacement text');
        $new = ConsentTemplateVersion::factory()->forTemplate($this->version->template)->create([
            'version_code' => 'V2', 'effective_from' => $nextDate, 'content_storage_key' => $key,
            'text_hash' => hash('sha256', 'Replacement text'),
        ]);
        $this->travel(3)->days();
        $this->postJson($this->url, $this->draft())->assertNotFound();
        $this->postJson($this->url, ['template_version_id' => $new->id] + $this->draft())->assertStatus(303);
        $this->getJson($url.'/wording')->assertOk()->assertJsonPath('text', self::TEXT)
            ->assertJsonPath('locale_code', 'en')->assertJsonPath('version_code', 'V1')->assertJsonMissingPath('confirmation');
        $this->assertSame($this->version->id, $row->refresh()->template_version_id);
        $this->assertTrue($signedAt->equalTo($row->given_at));
        $this->assertSame('given', $row->consent_status);
    }

    public function test_changed_wording_or_inactive_template_cannot_be_signed(): void
    {
        $this->verified();
        $row = PatientConsent::factory()->forCapture($this->patient, $this->version, $this->actor)->create();
        $url = $this->url.'/'.$row->id;
        $input = ['accepted' => true, 'confirmation' => $this->getJson($url.'/wording')->json('confirmation')];
        Storage::disk('local')->put($this->version->content_storage_key, 'Changed');
        $this->patchJson($url.'/give', $input)->assertStatus(409);
        $this->getJson($url.'/wording')->assertStatus(409);
        $this->version->template->update(['is_active' => false]);
        $this->patchJson($url.'/give', $input)->assertNotFound();
        $this->assertSame('draft', $row->refresh()->consent_status);
    }

    public function test_evidence_is_never_returned_or_flashed_and_void_reason_is_signed(): void
    {
        $this->verified();
        $secret = 'synthetic-private-reference';
        $this->from($this->url)->post($this->url, ['evidence_storage_key' => $secret] + $this->draft())
            ->assertSessionHasErrors('evidence_storage_key')->assertSessionMissing('_old_input');
        $row = PatientConsent::factory()->forCapture($this->patient, $this->version, $this->actor)
            ->create(['consent_status' => 'given', 'given_at' => now(), 'evidence_storage_key' => $secret]);
        $url = $this->url.'/'.$row->id;
        $this->getJson($this->url)->assertOk()->assertDontSee($secret)->assertDontSee('evidence_storage_key');
        $this->getJson($url.'/wording')->assertOk()->assertDontSee($secret);
        $this->patchJson($url.'/void', ['reason' => $secret])->assertJsonValidationErrors('reason')->assertDontSee($secret);
        $this->patchJson($url.'/void', ['reason' => 'duplicate'])->assertStatus(303);
        $this->assertSame('voided', $row->refresh()->consent_status);
        $this->assertSame($secret, $row->evidence_storage_key);
        $log = AuditLog::where('action', 'patient_consent.voided')->sole();
        $change = (array) DB::table('audit_log_changes')->where('audit_log_id', $log->id)->sole();
        $this->assertSame('duplicate', $change['new_value']);
        $this->assertTrue(app(AuditTrail::class)->verifyChange($change));
        $this->assertStringNotContainsString($secret, json_encode([$log, $change], JSON_THROW_ON_ERROR));
    }

    public function test_audit_failure_rolls_back_create(): void
    {
        $this->verified();
        DB::unprepared("CREATE TRIGGER reject_consent_change BEFORE INSERT ON audit_logs
            WHEN NEW.entity_type = 'patient_consent' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            app(PatientConsentService::class)->change($this->actor, 41, $this->patient->id, 'create', null, $this->draft());
            $this->fail('Expected an audit failure.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('fixture audit failure', $error->getMessage());
        }
        $this->assertDatabaseCount('patient_consents', 0);
    }
}

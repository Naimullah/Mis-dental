<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Patients\PatientService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

final class PatientRegistryTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const GRANTS = [
        P::VIEW_PATIENTS, P::CREATE_PATIENTS, P::UPDATE_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA,
        P::VIEW_PATIENT_DOCUMENTS, P::MANAGE_PATIENT_DOCUMENTS, P::REVIEW_PATIENT_DUPLICATES,
        P::VIEW_PATIENT_ADDRESSES, P::MANAGE_PATIENT_ADDRESSES, P::VERIFY_PATIENT_CONTACT,
        P::VIEW_PATIENT_ALLERGIES, P::CREATE_PATIENT_ALLERGIES, P::UPDATE_PATIENT_ALLERGIES,
        P::VIEW_PATIENT_MEDICAL_CONDITIONS, P::CREATE_PATIENT_MEDICAL_CONDITIONS, P::UPDATE_PATIENT_MEDICAL_CONDITIONS,
    ];

    private array $f;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-12-20 10:00:00');
        $this->f = $this->fixture(51, true);
        $this->actingAs($this->staff($this->f));
        $this->path = '/clinics/51/branches/'.$this->f['branch'].'/patients/'.$this->f['patient'];
        config(['patient-registry.lookup_key' => str_repeat('k', 32), 'patient-registry.delivery_url' => 'https://test.invalid/send', 'patient-registry.delivery_token' => 'fixture']);
        Http::preventStrayRequests();
    }

    private function staff(array $f, array $grants = self::GRANTS, ?User $existing = null): User
    {
        $user = $existing ?? User::factory()->create(['scope' => 'clinic']);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id, 'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 's01_'.$membership, 'name' => 'Review '.$membership, 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($grants as $code) {
            $permission = P::where('code', $code)->first() ?? P::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    public function test_sidebar_opens_authorized_branch_queue_and_patient_sections(): void
    {
        $base = dirname($this->path);
        $this->get('/patient-registry?section=documents')->assertRedirect($base.'?section=documents');
        $this->get('/patient-registry?section=register')->assertRedirect($base.'/register');
        $this->get($base.'?section=addresses&q=Demo')->assertInertia(fn ($page) => $page
            ->where('patientNavigation.active', 'addresses')
            ->where('patientNavigation.links.documents.url', $base.'?section=documents')
            ->where('patientNavigation.links.register.url', $base.'/register')
            ->where('patientNavigation.links.reviews.url', $base.'?section=reviews&pending_reviews=1')
            ->where('filters.section', 'addresses')
            ->where('sectionTitle', 'Address history'));
        $this->get($this->path.'?section=documents')->assertInertia(fn ($page) => $page
            ->where('patientNavigation.active', 'documents')
            ->where('patientNavigation.links.conditions.url', $this->path.'?section=conditions')
            ->where('patientNavigation.links.methods.url', $this->path.'?section=methods')
            ->where('patientNavigation.links.contacts.url', $this->path.'?section=contacts')
            ->where('patientNavigation.links.allergies.url', $this->path.'?section=allergies')
            ->missing('patientNavigation.links.medications')
            ->where('section', 'documents'));
        $this->actingAs($this->staff($this->f, [P::VIEW_PATIENTS, P::VIEW_PATIENT_ALLERGIES, P::VIEW_PATIENT_DOCUMENTS]));
        $this->get($base)->assertInertia(fn ($page) => $page->has('patientNavigation.links', 1)
            ->has('patientNavigation.links.allergies')->missing('patientNavigation.links.documents'));
        $this->get('/patient-registry?section=documents')->assertForbidden();
        $this->get($this->path.'?section=documents')->assertForbidden();
        $this->get($base.'?section=addresses')->assertForbidden();
    }

    public function test_sidebar_preserves_multi_branch_choices_without_combining_grants(): void
    {
        $other = $this->f;
        $other['branch'] = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second branch', 'status' => 'draft',
        ]);
        $other['patient'] = DB::table('patients')->insertGetId([
            'clinic_id' => 51, 'patient_no' => 'PT-000004', 'registered_at_branch_id' => $other['branch'],
            'first_name' => 'Test', 'last_name' => 'Example', 'birth_date_precision' => 'unknown',
            'created_by' => $other['user'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        $staff = auth()->user();
        $this->staff($other, [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_MEDICATIONS], $staff);
        $otherBase = '/clinics/51/branches/'.$other['branch'].'/patients';
        $this->get('/patient-registry?section=methods')->assertInertia(fn ($page) => $page
            ->component('clinic/patients/branches')->has('branches', 2)
            ->where('patientNavigation.links.documents.url', '/patient-registry?section=documents')
            ->where('patientNavigation.links.medications.url', '/patient-registry?section=medications'));
        $this->get('/patient-registry?section=documents')->assertRedirect(dirname($this->path).'?section=documents');
        $this->get('/patient-registry?section=medications')->assertRedirect($otherBase.'?section=medications');
        $this->get($otherBase.'/'.$other['patient'])->assertInertia(fn ($page) => $page
            ->missing('patientNavigation.links.documents')
            ->where('patientNavigation.links.medications.url', $otherBase.'/'.$other['patient'].'/medications'));
    }

    public function test_resolution_reopen_recurrence_and_notes_history_are_preserved(): void
    {
        $url = $this->path.'/medical-conditions';
        $condition = MedicalCondition::factory()->create(['is_active' => true]);
        $data = ['condition_id' => $condition->id, 'onset_on' => '2025-01-01', 'notes' => 'First confidential note'];
        $this->postJson($url, $data)->assertRedirect();
        $id = DB::table('patient_medical_conditions')->value('id');
        $this->putJson("$url/$id", ['status' => 'resolved', 'resolved_on' => '2025-01-05', 'notes' => 'Second'])->assertRedirect();
        $this->putJson("$url/$id", ['status' => 'active'])->assertRedirect();
        $this->assertDatabaseHas('patient_condition_events', ['previous_resolved_on' => '2025-01-05', 'to_status' => 'active']);
        $encrypted = DB::table('patient_condition_events')->whereNotNull('previous_notes_encrypted')->value('previous_notes_encrypted');
        $this->assertSame($data['notes'], Crypt::decryptString($encrypted));
        $this->putJson("$url/$id", ['status' => 'resolved', 'resolved_on' => '2025-01-08'])->assertRedirect();
        $this->postJson($url, $data)->assertUnprocessable();
        $this->postJson($url, ['onset_on' => '2025-02-01'] + $data)->assertRedirect();
        $this->putJson("$url/$id", ['status' => 'active'])->assertUnprocessable();
        $this->get($this->path)->assertInertia(fn (AssertableInertia $page) => $page->has('medicalHistory.rows', 2)->has('medicalHistory.rows.1.history', 4));
        $this->assertStringNotContainsString('confidential', json_encode(DB::table('audit_log_changes')->get()));
        $this->expectException(QueryException::class);
        DB::table('patient_condition_events')->delete();
    }

    public function test_allergy_review_tracks_same_second_edits(): void
    {
        $url = $this->path.'/allergies';
        $this->postJson($url, ['substance_name' => 'Example', 'reaction' => 'Test', 'severity' => 'mild'])->assertRedirect();
        $path = $url.'/'.DB::table('patient_allergies')->value('id');
        $this->patchJson($path.'/review')->assertRedirect();
        $this->putJson($path, ['severity' => 'severe'])->assertRedirect();
        $this->get($this->path)->assertInertia(fn ($page) => $page->where('patientAllergies.data.0.needs_review', true));
        $this->patchJson($path.'/review')->assertRedirect();
        $this->get($this->path)->assertInertia(fn ($page) => $page->where('patientAllergies.data.0.needs_review', false));
        $this->assertDatabaseCount('patient_allergy_events', 3);
    }

    public function test_review_queue_and_immutable_decisions_without_merging(): void
    {
        $url = $this->path.'/duplicate-reviews';
        $this->postJson($url, ['patient_no' => 'PT-000001'])->assertUnprocessable();
        $this->postJson($url, ['patient_no' => 'PT-000002'])->assertStatus(303);
        $this->get(dirname($this->path).'?pending_reviews=1')->assertInertia(fn ($page) => $page->has('patients.data', 1)->where('patients.data.0.id', $this->f['patient']));
        $this->postJson($url, ['patient_no' => 'PT-000002'])->assertUnprocessable();
        $this->get($this->path)->assertInertia(fn ($page) => $page->where('registry.reviews.0.patient_no', 'PT-000002'));
        $id = DB::table('patient_duplicate_reviews')->value('id');
        $this->patchJson("$url/$id", ['result' => 'duplicate', 'notes' => 'Review only'])->assertStatus(303);
        $this->get(dirname($this->path).'?pending_reviews=1')->assertInertia(fn ($page) => $page->has('patients.data', 0));
        $this->patchJson("$url/$id", ['result' => 'distinct'])->assertNotFound();
        $this->assertDatabaseHas('patients', ['id' => $this->f['patient'], 'status' => 'active']);
        DB::table('patient_number_sequences')->insert(['clinic_id' => 51, 'last_value' => 3]);
        $registration = app(PatientService::class)->register(auth()->user(), ClinicBranch::findOrFail($this->f['branch']), [
            'first_name' => 'Demo', 'last_name' => 'Patient2', 'birth_date_precision' => 'unknown',
        ]);
        $this->assertTrue($registration['likelyDuplicate']);
        $this->assertDatabaseHas('patient_duplicate_reviews', ['candidate_patient_id' => $registration['patient']->id, 'matched_patient_id' => $this->f['patient2'], 'result' => null]);
    }

    private function address(): array
    {
        $area = DB::table('administrative_areas')->insertGetId(['country_code' => 'AF', 'level_code' => 'province', 'canonical_name' => 'Sample', 'is_active' => true]);

        return ['administrative_area_id' => $area, 'city_or_locality' => 'Sample', 'street_address' => 'Private street', 'address_type' => 'current'];
    }

    public function test_addresses_end_in_place_and_retain_previous_versions(): void
    {
        $url = $this->path.'/addresses';
        $address = $this->address();
        $this->postJson($url, ['country_code' => 'XX'] + $address)->assertUnprocessable();
        $this->postJson($url, $address)->assertStatus(303);
        $this->travel(2)->days();
        $this->postJson($url, ['street_address' => 'New'] + $address)->assertStatus(303);
        $this->assertSame(1, DB::table('patient_addresses')->whereNull('valid_to')->count());
        $this->get($this->path)->assertInertia(fn ($page) => $page->has('registry.addresses', 2)->where('registry.addresses.1.street_address', 'Private street'));
        $id = DB::table('patient_addresses')->max('id');
        $this->patchJson("$url/$id/end")->assertStatus(303);
        $this->assertSame(0, DB::table('patient_addresses')->whereNull('valid_to')->count());
        $this->assertStringNotContainsString('Private street', json_encode(DB::table('audit_log_changes')->get()));
        $this->expectException(QueryException::class);
        DB::table('patient_addresses')->update(['street_address' => 'Overwritten']);
    }

    public function test_document_masking_verification_and_primary(): void
    {
        $url = $this->path.'/identity-documents';
        $type = DB::table('identity_document_types')->insertGetId(['country_code' => 'AF', 'code' => 'DOC', 'name' => 'Document', 'is_active' => true]);
        $data = ['document_type_id' => $type, 'document_number' => 'AB87654321', 'issued_on' => '2021-01-01'];
        $this->postJson($url, ['expires_on' => '2019-01-01'] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertStatus(303);
        $this->postJson($url, ['document_number' => 'ab87654321'] + $data)->assertUnprocessable();
        $doc = DB::table('patient_identity_documents')->first();
        $this->assertSame('AB87654321', Crypt::decryptString($doc->document_number_encrypted));
        $this->patchJson("$url/$doc->id/primary")->assertUnprocessable();
        $this->patchJson("$url/$doc->id/verify", ['document_number' => 'Wrong'])->assertUnprocessable();
        $this->patchJson("$url/$doc->id/verify", ['document_number' => 'AB87654321'])->assertStatus(303);
        $this->patchJson("$url/$doc->id/primary")->assertStatus(303);
        $this->assertDatabaseHas('patient_identity_documents', ['is_primary' => 1, 'verified_by' => auth()->id()]);
        $this->get($this->path)->assertDontSee('AB87654321')->assertDontSee($doc->document_number_hmac)
            ->assertInertia(fn ($page) => $page->where('registry.documents.0.masked', '••••4321')->missing('registry.documents.0.document_number_encrypted'));
        $this->assertStringNotContainsString('AB87654321', json_encode(DB::table('audit_log_changes')->get()));
        $this->expectException(QueryException::class);
        DB::table('patient_identity_documents')->delete();
    }

    public function test_authorization_and_cross_clinic_isolation(): void
    {
        $address = $this->address();
        $this->postJson($this->path.'/addresses', $address)->assertStatus(303);
        $this->actingAs($this->staff($this->f, [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA]));
        $this->get($this->path)->assertInertia(fn ($page) => $page->missing('registry.addresses')->missing('registry.documents')->missing('registry.reviews'));
        $this->postJson($this->path.'/addresses', $address)->assertForbidden();
        $this->postJson($this->path.'/contact-methods/1/send-code')->assertForbidden();
        $other = $this->fixture(52, true);
        $this->actingAs($this->staff($other));
        $this->postJson($this->path.'/addresses', $address)->assertForbidden();
        $otherUrl = '/clinics/52/branches/'.$other['branch'].'/patients/'.$other['patient'];
        $this->patchJson($otherUrl.'/addresses/1/end')->assertNotFound();
        $this->get($otherUrl)->assertDontSee('Private street');
    }

    public function test_failed_delivery_and_contact_changes_cannot_verify_a_stale_destination(): void
    {
        Http::fake(['test.invalid/*' => Http::sequence()->push([], 503)->push([], 202)->push([], 202)]);
        $this->postJson($this->path.'/contact-methods', ['method_type' => 'email', 'value' => 'a@example.org', 'is_primary' => true])->assertRedirect();
        $url = $this->path.'/contact-methods/'.DB::table('patient_communication_methods')->value('id');
        $this->postJson("$url/send-code")->assertJsonValidationErrors('verification_code');
        $this->assertDatabaseHas('patient_contact_challenges', ['digest' => null]);
        $this->travel(2)->minutes();
        $this->postJson("$url/send-code")->assertStatus(303);
        $code = Http::recorded()->last()[0]->data()['code'];
        $this->putJson($url, ['value' => 'b@example.org'])->assertRedirect();
        $this->postJson("$url/verify", ['verification_code' => $code])->assertUnprocessable();
        $this->travel(2)->minutes();
        $this->postJson("$url/send-code")->assertStatus(303);
        $new = Http::recorded()->last()[0]->data()['code'];
        $this->deleteJson($url)->assertRedirect();
        $this->patchJson("$url/restore")->assertRedirect();
        $this->postJson("$url/verify", ['verification_code' => $new])->assertUnprocessable();
        $this->assertNull(DB::table('patient_communication_methods')->value('verified_at'));
    }

    public function test_audit_failure_rolls_back_replacement_address_and_events(): void
    {
        $data = $this->address();
        $url = $this->path.'/addresses';
        $this->postJson($url, $data)->assertStatus(303);
        DB::unprepared("CREATE TRIGGER fail_s01 BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT,'audit failure'); END");
        $this->postJson($url, ['street_address' => 'Changed'] + $data)->assertStatus(500);
        $this->assertDatabaseCount('patient_addresses', 1);
        $this->assertDatabaseHas('patient_addresses', ['street_address' => 'Private street', 'valid_to' => null]);
    }

    public function test_delivery_uses_stored_destination_codes_expire_and_edits_invalidate(): void
    {
        Http::fake(['test.invalid/*' => Http::response([], 202)]);
        foreach (['email' => 'a@example.org', 'phone' => '+93700123456', 'whatsapp' => '+93700123457'] as $type => $value) {
            $this->postJson($this->path.'/contact-methods', ['method_type' => $type, 'value' => $value, 'is_primary' => true])->assertRedirect();
            $id = DB::table('patient_communication_methods')->max('id');
            $url = $this->path.'/contact-methods/'.$id;
            $this->postJson("$url/send-code", ['destination' => 'other'])->assertStatus(303);
            $payload = Http::recorded()->last()[0]->data();
            $this->assertSame($type, $payload['channel']);
            $this->assertSame($value, $payload['destination']);
            $code = ['verification_code' => $payload['code']];
            $this->postJson("$url/send-code")->assertUnprocessable();
            $this->postJson("$url/verify", $code)->assertStatus(303);
            $this->postJson("$url/verify", $code)->assertUnprocessable();
            $this->assertNotNull(DB::table('patient_communication_methods')->where('id', $id)->value('verified_at'));
        }
        $this->putJson($url, ['value' => '+93700123458'])->assertRedirect();
        $this->assertNull(DB::table('patient_communication_methods')->where('id', $id)->value('verified_at'));
        $this->travel(2)->minutes();
        $this->postJson("$url/send-code")->assertStatus(303);
        $code = ['verification_code' => Http::recorded()->last()[0]->data()['code']];
        $this->travel(11)->minutes();
        $this->postJson("$url/verify", $code)->assertUnprocessable();
        $this->postJson("$url/send-code")->assertStatus(303);
        $code = ['verification_code' => Http::recorded()->last()[0]->data()['code']];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson("$url/verify", ['verification_code' => '000000'])->assertUnprocessable();
        }
        $this->postJson("$url/verify", $code)->assertUnprocessable();
        $this->assertDatabaseHas('patient_contact_challenges', ['method_id' => $id, 'attempts' => 5, 'digest' => null]);
    }
}

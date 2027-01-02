<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientDuplicateReview;
use App\Models\Patients\PatientIdentityDocument;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Patients\PatientService;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Seeders\Patients\DemoPatientDuplicateReviewSeeder;
use Database\Seeders\Patients\DemoPatientIdentityDocumentSeeder;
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
        P::VIEW_PATIENT_DOCUMENTS, P::CREATE_PATIENT_DOCUMENTS, P::UPDATE_PATIENT_DOCUMENTS,
        P::VIEW_PATIENT_DUPLICATE_REVIEWS, P::CREATE_PATIENT_DUPLICATE_REVIEWS, P::UPDATE_PATIENT_DUPLICATE_REVIEWS,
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

    public function test_review_permissions_registration_warning_and_explicit_grants(): void
    {
        $view = [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_DUPLICATE_REVIEWS];
        $url = $this->path.'/duplicate-reviews';
        $pair = ['patient_no' => 'PT-000002'];
        $this->actingAs($this->staff($this->f, [...$view, P::CREATE_PATIENTS, P::REVIEW_PATIENT_DUPLICATES]));
        DB::table('patient_number_sequences')->insert(['clinic_id' => 51, 'last_value' => 3]);
        $registration = app(PatientService::class)->register(auth()->user(), ClinicBranch::findOrFail($this->f['branch']), [
            'first_name' => 'Demo', 'last_name' => 'Patient2', 'birth_date_precision' => 'unknown',
        ]);
        $this->assertTrue($registration['likelyDuplicate']);
        $this->assertDatabaseCount('patients', 4);
        $this->assertDatabaseCount('patient_duplicate_reviews', 0);
        $this->post($url, $pair)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->patchJson("$url/1", ['result' => 'duplicate'])->assertForbidden();

        $this->actingAs($this->staff($this->f, [...$view, P::CREATE_PATIENT_DUPLICATE_REVIEWS]));
        $this->postJson($url, $pair)->assertStatus(303);
        $id = DB::table('patient_duplicate_reviews')->value('id');
        $this->patchJson("$url/$id", ['result' => 'distinct'])->assertForbidden();
        $this->actingAs($this->staff($this->f, [...$view, P::UPDATE_PATIENT_DUPLICATE_REVIEWS]));
        $this->postJson($url, $pair)->assertForbidden();
        $this->patchJson("$url/$id", ['result' => 'distinct'])->assertStatus(303);
        $this->getJson("$url/$id/notes")->assertOk()->assertExactJson(['notes' => null]);

        foreach ([P::VIEW_PATIENT_DUPLICATE_REVIEWS, P::VIEW_SENSITIVE_PATIENT_DATA] as $missing) {
            $this->actingAs($this->staff($this->f, [...array_diff(self::GRANTS, [$missing]), P::REVIEW_PATIENT_DUPLICATES]));
            $this->get(dirname($this->path).'?pending_reviews=1')->assertForbidden();
            $this->get($this->path.'?section=reviews')->assertForbidden();
            $this->getJson("$url/$id/notes")->assertForbidden();
            $this->postJson($url, $pair)->assertForbidden();
            $this->patchJson("$url/$id", ['result' => 'duplicate'])->assertForbidden();
        }

        DB::table('roles')->insert(['code' => 'review_test', 'name' => 'Review test', 'scope' => 'clinic', 'is_system' => true]);
        config(['role-permission-matrix' => ['review_test' => ['clinic.*']]]);
        $sync = app(RolePermissionMatrixSync::class);
        $plan = $sync->sync(false, false)['add'];
        foreach ([P::VIEW_PATIENT_DUPLICATE_REVIEWS, P::CREATE_PATIENT_DUPLICATE_REVIEWS, P::UPDATE_PATIENT_DUPLICATE_REVIEWS] as $code) {
            $this->assertNotContains('review_test:'.$code, $plan);
            config(['role-permission-matrix' => ['review_test' => [$code]]]);
            $this->assertSame(['review_test:'.$code], $sync->sync(false, false)['add']);
        }
    }

    public function test_reviews_journal_notes_only_on_demand_and_never_merge_patients(): void
    {
        $url = $this->path.'/duplicate-reviews';
        $opposite = dirname($this->path).'/'.$this->f['patient2'].'/duplicate-reviews';
        $before = DB::table('patients')->orderBy('id')->get()->toJson();
        $this->postJson($url, ['patient_no' => 'PT-000002'])->assertStatus(303);
        $this->postJson($opposite, ['patient_no' => 'PT-000001'])->assertUnprocessable();
        $id = DB::table('patient_duplicate_reviews')->sole()->id;
        $this->getJson("$url/$id/notes")->assertNotFound();
        $this->patchJson("$url/$id", ['result' => 'merge'])->assertJsonValidationErrors('result');
        $this->patchJson("$url/$id", ['result' => 'duplicate', 'reviewed_by' => 999])->assertUnprocessable();
        $this->patchJson("$url/$id", ['result' => 'distinct', 'notes' => str_repeat('x', 1001)])->assertJsonValidationErrors('notes');
        $decision = ['result' => 'duplicate', 'notes' => 'Private review detail'];
        $this->patchJson("$opposite/$id", $decision)->assertStatus(303);
        $this->assertDatabaseHas('patient_duplicate_reviews', $decision + ['id' => $id, 'clinic_id' => 51, 'reviewed_by' => auth()->id()]);
        $this->assertNotNull(DB::table('patient_duplicate_reviews')->value('reviewed_at'));
        $this->assertSame($before, DB::table('patients')->orderBy('id')->get()->toJson());
        $this->get($this->path)->assertDontSee($decision['notes'])->assertInertia(fn ($page) => $page
            ->where('registry.reviews.0.patient_no', 'PT-000002')->missing('registry.reviews.0.notes')
            ->missing('registry.reviews.0.candidate_patient_id')->missing('registry.reviews.0.matched_patient_id'));
        $this->get(dirname($this->path).'/'.$this->f['patient2'])->assertInertia(fn ($page) => $page
            ->where('registry.reviews.0.patient_no', 'PT-000001')->where('registry.reviews.0.other_id', $this->f['patient']));
        $detail = $this->getJson("$url/$id/notes")->assertOk()->assertExactJson(['notes' => $decision['notes']]);
        $this->assertStringContainsString('no-store', $detail->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($decision['notes'], PatientDuplicateReview::findOrFail($id)->toJson());
        foreach (['opened', 'decided'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['clinic_id' => 51, 'actor_id' => auth()->id(), 'entity_id' => $id,
                'action' => 'patient_duplicate_review.'.$action]);
        }
        foreach (['audit_logs', 'audit_log_changes', 'patient_access_events'] as $table) {
            $this->assertStringNotContainsString($decision['notes'], DB::table($table)->get()->toJson());
        }
        DB::unprepared("CREATE TRIGGER fail_review_read BEFORE INSERT ON patient_access_events BEGIN SELECT RAISE(ABORT,'unavailable'); END");
        $this->getJson("$url/$id/notes")->assertStatus(503)->assertDontSee($decision['notes']);
    }

    public function test_review_access_requires_both_patients_and_the_signed_in_clinic(): void
    {
        $other = $this->fixture(52, true);
        $url = $this->path.'/duplicate-reviews';
        $foreign = '/clinics/52/branches/'.$other['branch'].'/patients/'.$other['patient'];
        $this->postJson(dirname($this->path).'/'.$other['patient'].'/duplicate-reviews', ['patient_no' => 'PT-000002'])->assertNotFound();
        $this->postJson($url, ['patient_no' => 'PT-000002', 'matched_patient_id' => $other['patient']])->assertUnprocessable();
        $this->postJson($url, ['patient_no' => 'PT-000002'])->assertStatus(303);
        $id = DB::table('patient_duplicate_reviews')->sole()->id;
        $this->patchJson(dirname($this->path).'/'.$this->f['patient3']."/duplicate-reviews/$id", ['result' => 'distinct'])->assertNotFound();
        $actor = auth()->user();
        $this->actingAs($this->staff($other));
        $this->get($this->path)->assertForbidden();
        $this->get($foreign)->assertInertia(fn ($page) => $page->has('registry.reviews', 0));
        $this->patchJson("$url/$id", ['result' => 'duplicate'])->assertForbidden();
        $this->patchJson("$foreign/duplicate-reviews/$id", ['result' => 'duplicate'])->assertNotFound();
        $this->assertNull(DB::table('patient_duplicate_reviews')->value('result'));
        $foreignActor = auth()->user();
        $this->actingAs($actor);
        $this->patchJson("$url/$id", ['result' => 'inconclusive', 'notes' => 'Clinic private'])->assertStatus(303);
        $this->actingAs($foreignActor);
        $this->getJson("$url/$id/notes")->assertForbidden()->assertDontSee('Clinic private');
        $this->getJson("$foreign/duplicate-reviews/$id/notes")->assertNotFound()->assertDontSee('Clinic private');

        foreach (['candidate_patient_id', 'matched_patient_id'] as $key) {
            try {
                DB::table('patient_duplicate_reviews')->insert([$key => $other['patient']] + [
                    'clinic_id' => 51, 'candidate_patient_id' => $this->f['patient'], 'matched_patient_id' => $this->f['patient2'],
                ]);
                $this->fail('A cross-clinic review was inserted.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('FOREIGN KEY constraint failed', $error->getMessage());
            }
        }
    }

    public function test_reviews_hide_a_matched_patient_outside_the_branch(): void
    {
        $branch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 51, 'code' => 'OUTSIDE', 'name' => 'Outside', 'is_main_branch' => false, 'status' => 'draft',
        ]);
        $outside = DB::table('patients')->insertGetId([
            'clinic_id' => 51, 'patient_no' => 'PT-000004', 'registered_at_branch_id' => $branch,
            'first_name' => 'Demo', 'last_name' => 'Outside', 'birth_date_precision' => 'unknown', 'status' => 'active',
            'created_by' => $this->f['user'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = $this->path.'/duplicate-reviews';
        $this->postJson($url, ['patient_no' => 'PT-000004'])->assertUnprocessable();
        $id = DB::table('patient_duplicate_reviews')->insertGetId([
            'clinic_id' => 51, 'candidate_patient_id' => $this->f['patient'], 'matched_patient_id' => $outside,
        ]);
        $this->get($this->path)->assertInertia(fn ($page) => $page->has('registry.reviews', 0));
        $this->get(dirname($this->path).'?pending_reviews=1')->assertInertia(fn ($page) => $page->has('patients.data', 0));
        $this->patchJson("$url/$id", ['result' => 'duplicate'])->assertNotFound();
        DB::table('patient_duplicate_reviews')->where('id', $id)->update(['result' => 'distinct', 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'notes' => 'Hidden']);
        $this->getJson("$url/$id/notes")->assertNotFound()->assertDontSee('Hidden');
    }

    public function test_review_audit_failures_roll_back_both_changes(): void
    {
        $url = $this->path.'/duplicate-reviews';
        $this->postJson($url, ['patient_no' => 'PT-000002'])->assertStatus(303);
        $id = DB::table('patient_duplicate_reviews')->value('id');
        DB::unprepared("CREATE TRIGGER fail_review_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT,'audit failure'); END");
        $this->patchJson("$url/$id", ['result' => 'inconclusive', 'notes' => 'Never disclose'])->assertStatus(500)->assertDontSee('Never disclose');
        $this->postJson($url, ['patient_no' => 'PT-000003'])->assertStatus(500);
        $this->assertDatabaseCount('patient_duplicate_reviews', 1);
        $this->assertDatabaseHas('patient_duplicate_reviews', ['id' => $id, 'result' => null, 'reviewed_by' => null, 'notes' => null]);
    }

    public function test_review_index_factory_seed_and_retention_rules(): void
    {
        $this->assertSame(['clinic_id', 'candidate_patient_id', 'matched_patient_id', 'reviewed_by'],
            array_column(DB::select("PRAGMA index_info('patient_reviews_pair_reviewer')"), 'name'));
        $made = PatientDuplicateReview::factory()->forPair(Patient::findOrFail($this->f['patient2']), Patient::findOrFail($this->f['patient3']))->create();
        $this->assertSame(51, $made->getAttribute('clinic_id'));
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientDuplicateReviewSeeder::class);
        $this->seed(DemoPatientDuplicateReviewSeeder::class);
        $this->assertDatabaseCount('patient_duplicate_reviews', 2);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'patient_duplicate_review.opened')->count());
        $rows = DB::table('patient_duplicate_reviews')->where('id', $made->getKey());
        $rows->update(['result' => 'inconclusive', 'reviewed_by' => auth()->id(), 'reviewed_at' => now()]);
        foreach ([fn () => $rows->update(['result' => 'duplicate']), fn () => $rows->delete()] as $write) {
            try {
                $write();
                $this->fail('A completed review was altered.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('Retain patient evidence', $error->getMessage());
            }
        }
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

    private function documentData(): array
    {
        $type = DB::table('identity_document_types')->insertGetId(['country_code' => 'AF', 'code' => 'DOC', 'name' => 'Document', 'is_active' => true]);

        return ['document_type_id' => $type, 'document_number' => 'DEMO180024', 'issued_on' => '2025-01-01'];
    }

    public function test_document_isolation_in_routes_service_and_composite_key(): void
    {
        $data = $this->documentData();
        $other = $this->fixture(52, true);
        $url = $this->path.'/identity-documents';
        $this->postJson(dirname($this->path).'/'.$other['patient'].'/identity-documents', $data)->assertNotFound();
        $this->postJson($url, ['clinic_id' => 52] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertStatus(303);
        $doc = DB::table('patient_identity_documents')->sole();

        $this->actingAs($this->staff($other));
        $profile = '/clinics/52/branches/'.$other['branch'].'/patients/'.$other['patient'];
        $this->get($this->path.'?section=documents')->assertForbidden();
        $this->get($profile)->assertInertia(fn ($page) => $page->has('registry.documents', 0));
        $this->patchJson("$url/$doc->id/verify", ['document_number' => $data['document_number']])->assertForbidden();
        $this->patchJson("$profile/identity-documents/$doc->id/verify", ['document_number' => $data['document_number']])->assertNotFound();
        $this->patchJson("$profile/identity-documents/$doc->id/primary")->assertNotFound();
        $this->assertDatabaseHas('patient_identity_documents', ['id' => $doc->id, 'verified_at' => null, 'is_primary' => false]);
        $this->postJson($profile.'/identity-documents', $data)->assertStatus(303);
        $this->assertNotSame($doc->document_number_hmac, DB::table('patient_identity_documents')->where('clinic_id', 52)->value('document_number_hmac'));

        $row = (array) $doc;
        unset($row['id']);
        $row['document_number_hmac'] = str_repeat('a', 64);
        $row['patient_id'] = $other['patient'];
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        DB::table('patient_identity_documents')->insert($row);
    }

    public function test_document_writes_require_explicit_separate_permissions(): void
    {
        $data = $this->documentData();
        $url = $this->path.'/identity-documents';
        $view = [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_DOCUMENTS];
        $this->actingAs($this->staff($this->f, [...$view, P::MANAGE_PATIENT_DOCUMENTS]));
        $this->postJson($url, $data)->assertForbidden();
        $this->patchJson("$url/1/primary")->assertForbidden();
        $this->post($url, $data)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->get($this->path)->assertInertia(fn ($page) => $page->where('registry.can.document', false)
            ->where('registry.can.updateDocument', false)->missing('registry.types'));
        $this->actingAs($this->staff($this->f, [...$view, P::CREATE_PATIENT_DOCUMENTS]));
        $this->postJson($url, $data)->assertStatus(303);
        $id = DB::table('patient_identity_documents')->value('id');
        $this->patchJson("$url/$id/verify", ['document_number' => $data['document_number']])->assertForbidden();
        $this->actingAs($this->staff($this->f, [...$view, P::UPDATE_PATIENT_DOCUMENTS]));
        $this->postJson($url, $data)->assertForbidden();
        $this->patchJson("$url/$id/verify", ['document_number' => $data['document_number']])->assertStatus(303);

        DB::table('roles')->insert(['code' => 'test_wildcard', 'name' => 'Test wildcard', 'scope' => 'clinic', 'is_system' => true]);
        config(['role-permission-matrix' => ['test_wildcard' => ['clinic.*']]]);
        $sync = app(RolePermissionMatrixSync::class);
        $plan = $sync->sync(false, false)['add'];
        $this->assertContains('test_wildcard:'.P::VIEW_PATIENT_DOCUMENTS, $plan);
        $this->assertNotContains('test_wildcard:'.P::CREATE_PATIENT_DOCUMENTS, $plan);
        $this->assertNotContains('test_wildcard:'.P::UPDATE_PATIENT_DOCUMENTS, $plan);
        config(['role-permission-matrix' => ['test_wildcard' => [P::CREATE_PATIENT_DOCUMENTS]]]);
        $this->assertSame(['test_wildcard:'.P::CREATE_PATIENT_DOCUMENTS], $sync->sync(false, false)['add']);
    }

    public function test_document_type_format_input_redaction_and_lookup_key(): void
    {
        $data = $this->documentData();
        $url = $this->path.'/identity-documents';
        DB::table('identity_document_types')->where('id', $data['document_type_id'])->update(['optional_format_regex' => 'DEMO[0-9]{6}']);
        $this->post($url, ['document_number' => 'PRIVATE'] + $data)->assertSessionHasErrors('document_number')
            ->assertSessionMissing('_old_input.document_number');
        $this->postJson($url, ['document_number_hmac' => 'fake'] + $data)->assertUnprocessable();
        config(['patient-registry.lookup_key' => null]);
        $this->postJson($url, $data)->assertJsonValidationErrors('document_number');
        $this->assertDatabaseCount('patient_identity_documents', 0);
        config(['patient-registry.lookup_key' => str_repeat('k', 32)]);
        $this->postJson($url, $data)->assertStatus(303);
        DB::table('identity_document_types')->where('id', $data['document_type_id'])->update(['is_active' => false]);
        $this->postJson($url, ['document_number' => 'DEMO123456'] + $data)->assertUnprocessable();
    }

    public function test_short_numbers_are_fully_masked_and_a_type_cannot_claim_another_country(): void
    {
        $data = $this->documentData();
        $this->postJson($this->path.'/identity-documents', ['document_number' => 'Z9A8'] + $data)->assertStatus(303);
        $this->get($this->path)->assertDontSee('Z9A8')
            ->assertInertia(fn ($page) => $page->where('registry.documents.0.masked', '••••'));
        DB::table('countries')->insertOrIgnore(['iso2' => 'DE', 'iso3' => 'DEU', 'english_name' => 'Germany', 'is_active' => true]);
        $row = (array) DB::table('patient_identity_documents')->sole();
        unset($row['id']);
        $row['document_number_hmac'] = str_repeat('b', 64);
        $row['issuing_country_code'] = 'DE';
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        DB::table('patient_identity_documents')->insert($row);
    }

    public function test_document_changes_are_audited_without_secrets_and_rollback_on_failure(): void
    {
        $data = $this->documentData();
        $url = $this->path.'/identity-documents';
        foreach (['DEMO180024', 'DEMO180025'] as $number) {
            $this->postJson($url, ['document_number' => $number] + $data)->assertStatus(303);
            $id = DB::table('patient_identity_documents')->max('id');
            $this->patchJson("$url/$id/verify", ['document_number' => $number])->assertStatus(303);
            $this->patchJson("$url/$id/primary")->assertStatus(303);
            foreach (['document', 'verifydocument', 'primary'] as $action) {
                $this->assertDatabaseHas('audit_logs', ['clinic_id' => 51, 'actor_id' => auth()->id(), 'entity_id' => $id,
                    'action' => 'patient_identity_document.'.$action]);
            }
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_identity_document.demoted', 'clinic_id' => 51]);
        $this->assertSame($id, DB::table('patient_identity_documents')->where('is_primary', true)->sole()->id);
        $audit = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach (DB::table('patient_identity_documents')->get() as $row) {
            foreach ([$row->document_number_hmac, $row->document_number_encrypted, Crypt::decryptString($row->document_number_encrypted)] as $secret) {
                $this->assertStringNotContainsString($secret, $audit);
            }
        }
        DB::unprepared("CREATE TRIGGER fail_document_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT,'audit failure'); END");
        $this->postJson($url, ['document_number' => 'PRIVATE80026'] + $data)->assertStatus(500)->assertDontSee('PRIVATE80026');
        $this->assertDatabaseCount('patient_identity_documents', 2);
        $first = DB::table('patient_identity_documents')->min('id');
        $this->patchJson("$url/$first/primary")->assertStatus(500);
        $this->assertSame($id, DB::table('patient_identity_documents')->where('is_primary', true)->sole()->id);
    }

    public function test_document_index_model_factory_and_idempotent_demo_data(): void
    {
        $this->assertSame(['clinic_id', 'patient_id', 'document_type_id', 'issuing_country_code'],
            array_column(DB::select("PRAGMA index_info('patient_documents_owner_type_country')"), 'name'));
        $type = IdentityDocumentType::findOrFail($this->documentData()['document_type_id']);
        $patient = Patient::where('clinic_id', 51)->where('patient_no', 'PT-000002')->firstOrFail();
        $doc = PatientIdentityDocument::factory()->forPatient($patient, $type)->create()->refresh();
        $this->assertArrayNotHasKey('document_number_encrypted', $doc->toArray());
        $this->assertArrayNotHasKey('document_number_hmac', $doc->toArray());
        $this->assertFalse($doc->is_primary);
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientIdentityDocumentSeeder::class);
        $this->seed(DemoPatientIdentityDocumentSeeder::class);
        $this->assertDatabaseCount('patient_identity_documents', 2);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'patient_identity_document.created')->count());
        $this->expectException(QueryException::class);
        DB::table('patient_identity_documents')->where('id', $doc->id)->update(['issued_on' => '2020-01-01']);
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

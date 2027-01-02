<?php

namespace Tests\Feature;

use App\Models\Patients\PatientReview;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientConsent;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PatientReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Patient $patient;

    private ConsentTemplateVersion $version;

    private string $url;
    private string $directory;
    private string $queue;
    private PatientConsent $consent;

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
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 41, 'country_code' => 'AF', 'legal_name' => 'Branch operator',
            'registration_status' => 'registered', 'registration_number' => '001', 'registered_at' => '2020-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 41, 'legal_entity_id' => $entity,
            'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'code' => 'MAIN', 'name' => 'Test', 'status' => 'active']);
        $this->patient = Patient::factory()->registeredAt(ClinicBranch::findOrFail($branch), $this->actor, 'PT-000001')->create();
        $template = ConsentTemplate::factory()->create(['clinic_id' => 41, 'is_active' => true]);
        $key = ConsentTemplateVersion::storageKey(41, $template->id, 'en', 'V1');
        Storage::disk('local')->put($key, self::TEXT);
        $this->version = ConsentTemplateVersion::factory()->forTemplate($template)->create([
            'version_code' => 'V1', 'text_hash' => hash('sha256', self::TEXT), 'content_storage_key' => $key,
        ]);
        $this->consent = PatientConsent::factory()->forCapture($this->patient, $this->version, $this->actor)
            ->create(['consent_status' => 'given', 'given_at' => now()]);
        $this->url = '/portal/clinics/41/patients/'.$this->patient->id.'/branches/'.$branch.'/reviews';
        $this->queue = '/clinics/41/branches/'.$branch.'/patient-reviews';
        $this->directory = tempnam(sys_get_temp_dir(), 'review-test-');
        config(['patient-portal.directory' => $this->directory, 'patient-reviews.versions.41' => [$this->version->id]]);
        $this->grant();
        $this->actingAs($this->actor)->withoutVite();
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            unlink($this->directory);
        }
        parent::tearDown();
    }

    private function grant(array $replace = []): void
    {
        file_put_contents($this->directory, json_encode([$replace + [
            'user_id' => $this->actor->id, 'clinic_id' => 41, 'patient_id' => $this->patient->id,
            'verified_at' => now()->subMinute()->timestamp, 'expires_at' => now()->addHour()->timestamp,
            'revoked' => false, 'guardian' => false, 'relationship' => 'self',
            'review_branch_ids' => [$this->patient->registered_at_branch_id],
            'permissions' => [Permission::VIEW_PATIENT_CONSENTS, Permission::UPDATE_PATIENT_CONSENTS,
                Permission::VIEW_PATIENT_REVIEWS, Permission::CREATE_PATIENT_REVIEWS, Permission::UPDATE_PATIENT_REVIEWS,
                Permission::DELETE_PATIENT_REVIEWS, Permission::RESTORE_PATIENT_REVIEWS],
        ]], JSON_THROW_ON_ERROR));
    }

    private function moderator(): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $role = DB::table('roles')->insertGetId(['clinic_id' => 41, 'code' => 'review_moderator', 'name' => 'Moderator', 'scope' => 'clinic', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => Permission::where('code', Permission::MODERATE_PATIENT_REVIEWS)->value('id')]);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 41,
            'branch_id' => $this->patient->registered_at_branch_id, 'user_id' => $user->id,
            'starts_at' => now('UTC')->subDay()->toDateTimeString(), 'status' => 'active']);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role,
            'assigned_by' => User::factory()->create()->id]);

        return $user;
    }

    private function data(): array
    {
        return ['rating' => 5, 'review_text' => 'Private feedback', 'authored_locale_code' => 'en', 'consent_id' => $this->consent->id];
    }

    private function createReview(): string
    {
        $this->postJson($this->url, $this->data())->assertOk();

        return '/'.PatientReview::sole()->id;
    }

    private function revision(string $url): array
    {
        return ['revision' => $this->getJson($url)->assertOk()->json('revision')];
    }

    public function test_private_portal_lifecycle_and_audit(): void
    {
        $url = $this->url.$this->createReview();
        $this->getJson($this->url.'?rating=5&status=pending&locale=en')->assertJsonPath('reviews.total', 1)
            ->assertDontSee('Private feedback')->assertDontSee('review_text');
        $this->getJson($url)->assertJsonPath('review_text', 'Private feedback');
        $this->assertStringNotContainsString('Private feedback', DB::table('patient_reviews')->value('review_text'));
        $this->putJson($url, ['rating' => 3] + $this->data() + $this->revision($url))->assertOk();
        $this->assertSame(3, PatientReview::sole()->rating);
        $revision = $this->revision($url);
        config(['patient-reviews.retention_holds' => [41]]);
        $this->patchJson($url.'/delete', $revision)->assertForbidden();
        config(['patient-reviews.retention_holds' => []]);
        $this->patchJson($url.'/delete', $revision)->assertOk();
        $this->assertSame(0, PatientReview::count());
        $this->getJson($url)->assertJsonPath('review_text', null);
        $this->patchJson($url.'/restore', $this->revision($url))->assertOk();
        $this->assertDatabaseHas('patient_reviews', ['moderation_status' => 'pending', 'published_at' => null, 'deleted_at' => null]);
        $logs = DB::table('audit_logs')->where('entity_type', 'patient_review')->get();
        $this->assertCount(4, $logs);
        $this->assertStringNotContainsString('Private feedback', $logs->toJson());
    }

    public function test_separate_moderation_revision_checks_and_revocation(): void
    {
        $id = $this->createReview();
        $url = $this->url.$id;
        $queue = $this->queue.$id;
        $this->getJson($queue)->assertForbidden();
        $moderator = $this->moderator();
        $this->actingAs($moderator);
        $old = $this->revision($queue);
        $this->patchJson($queue.'/publish', $old)->assertUnprocessable();
        $this->actingAs($this->actor)->putJson($url, $this->data() + $old)->assertOk();
        $this->actingAs($moderator)->patchJson($queue.'/publish', $old + ['privacy_checked' => true])->assertConflict();
        $this->patchJson($queue.'/publish', $this->revision($queue) + ['privacy_checked' => true])->assertOk();
        $this->assertNotNull(PatientReview::sole()->published_at);
        $this->patchJson($queue.'/reject', $this->revision($queue))->assertConflict();
        $this->actingAs($this->actor)->patchJson('/portal/clinics/41/patients/'.$this->patient->id.'/consents/'.$this->consent->id.'/withdraw')
            ->assertRedirect();
        $this->assertDatabaseHas('patient_reviews', ['moderation_status' => 'pending', 'published_at' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_review.consent_revoked']);
        $this->actingAs($moderator)->getJson($queue)->assertUnprocessable();
    }

    public function test_identity_branch_consent_and_validation_fail_closed(): void
    {
        $id = $this->createReview();
        $this->postJson($this->url, ['moderation_status' => 'published'] + $this->data())->assertUnprocessable();
        $this->postJson($this->url, ['rating' => 6] + $this->data())->assertUnprocessable();
        $this->postJson($this->url, ['consent_id' => 999] + $this->data())->assertUnprocessable();
        config(['patient-reviews.versions.41' => []]);
        $this->postJson($this->url, $this->data())->assertUnprocessable();
        foreach ([['review_branch_ids' => []], ['revoked' => true], ['guardian' => true, 'relationship' => 'parent'],
            ['permissions' => []], ['patient_id' => 777], ['clinic_id' => 42]] as $change) {
            $this->grant($change);
            $this->getJson($this->url.$id)->assertForbidden();
            $this->putJson($this->url.$id, $this->data())->assertForbidden();
        }
    }

    public function test_cross_clinic_and_other_patient_links_are_rejected(): void
    {
        $url = $this->url.$this->createReview();
        $revision = $this->revision($url);
        Clinic::factory()->create(['id' => 42, 'status' => 'active']);
        $foreign = DB::table('clinic_branches')->insertGetId(['clinic_id' => 42, 'code' => 'OTHER', 'name' => 'Other']);
        $other = Patient::factory()->registeredAt(ClinicBranch::findOrFail($this->patient->registered_at_branch_id), $this->actor, 'PT-000002')->create();
        $consent = PatientConsent::factory()->forCapture($other, $this->version, $this->actor)
            ->create(['consent_status' => 'given', 'given_at' => now()]);
        $this->putJson($url, ['consent_id' => $consent->id] + $this->data() + $revision)->assertUnprocessable();
        $this->grant(['patient_id' => $other->id]);
        $otherUrl = str_replace('/patients/'.$this->patient->id.'/', '/patients/'.$other->id.'/', $url);
        $this->getJson($otherUrl)->assertNotFound();
        $this->putJson($otherUrl, $this->data() + $revision)->assertNotFound();
        $foreignUrl = str_replace('/clinics/41/', '/clinics/42/', $url);
        $this->getJson($foreignUrl)->assertForbidden();
        $this->putJson($foreignUrl, $this->data() + $revision)->assertForbidden();
        $record = (array) DB::table('patient_reviews')->sole();
        unset($record['id']);
        foreach (['branch_id' => $foreign, 'consent_id' => $consent->id, 'rating' => 0] as $field => $bad) {
            try {
                DB::table('patient_reviews')->insert([$field => $bad] + $record);
                $this->fail('Invalid direct insert');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_failed_audit_rolls_back_without_flashing_text(): void
    {
        $this->from($this->url)->post($this->url, ['rating' => 6] + $this->data())
            ->assertSessionHasErrors('rating')->assertSessionMissing('_old_input.review_text');
        DB::statement("CREATE TRIGGER reject_review_log BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'no audit'); END");
        $this->withoutExceptionHandling();
        try {
            $this->postJson($this->url, $this->data());
            $this->fail('Unaudited write succeeded');
        } catch (QueryException $error) {
            $this->assertStringNotContainsString('Private feedback', $error->getMessage());
        }
        $this->assertDatabaseCount('patient_reviews', 0);
    }

    public function test_portal_navigation_pagination_and_revoked_writes(): void
    {
        $base = '/portal/clinics/41/patients/'.$this->patient->id.'/consents';
        $this->get($base)->assertInertia(fn ($page) => $page->where('reviewLinks.0.url', $this->url));
        PatientReview::factory()->forConsent($this->consent, $this->patient->registered_at_branch_id)->count(11)->create();
        $this->get($this->url.'?page=2')->assertInertia(fn ($page) => $page->component('portal/patient-reviews/index')
            ->has('reviews.data', 1)->where('reviews.total', 11)->missing('reviews.data.0.review_text'));
        $url = $this->url.'/'.PatientReview::firstOrFail()->id;
        $this->patchJson($url.'/delete', $this->revision($url))->assertOk();
        $restore = $this->revision($url);
        $this->grant(['permissions' => [Permission::VIEW_PATIENT_REVIEWS]]);
        $this->patchJson($url.'/restore', $restore)->assertForbidden();
        $this->grant();
        $this->patchJson($base.'/'.$this->consent->id.'/withdraw')->assertRedirect();
        $this->patchJson($url.'/restore', $restore)->assertUnprocessable();
        $this->postJson($this->url, $this->data())->assertUnprocessable();
    }

    public function test_branch_moderator_actions_and_edited_publication_reset(): void
    {
        $id = $this->createReview();
        $url = $this->url.$id;
        $queue = $this->queue.$id;
        $moderator = $this->moderator();
        $this->actingAs($moderator)->getJson($this->queue)->assertOk()->assertDontSee('Private feedback');
        $this->patchJson($queue.'/reject', $this->revision($queue))->assertOk();
        $this->assertDatabaseHas('patient_reviews', ['moderation_status' => 'rejected']);
        $this->actingAs($this->actor);
        $this->putJson($url, $this->data() + $this->revision($url))->assertOk();
        $this->actingAs($moderator);
        $this->patchJson($queue.'/publish', $this->revision($queue) + ['privacy_checked' => true])->assertOk();
        $this->patchJson($queue.'/unpublish', $this->revision($queue))->assertOk();
        $this->patchJson($queue.'/publish', $this->revision($queue) + ['privacy_checked' => true])->assertOk();
        $this->actingAs($this->actor);
        $this->putJson($url, ['review_text' => 'Updated'] + $this->data() + $this->revision($url))->assertOk();
        $this->assertDatabaseHas('patient_reviews', ['moderation_status' => 'pending', 'published_at' => null]);
        $this->actingAs($moderator);
        $revision = $this->revision($queue);
        Storage::disk('local')->put($this->version->content_storage_key, 'Changed wording');
        $this->patchJson($queue.'/publish', $revision + ['privacy_checked' => true])->assertUnprocessable();
        $this->getJson($queue)->assertUnprocessable();
    }

    public function test_disposable_seed_and_database_protections(): void
    {
        $this->seed(\Database\Seeders\Patients\DemoPatientReviewSeeder::class);
        $this->seed(\Database\Seeders\Patients\DemoPatientReviewSeeder::class);
        $this->assertDatabaseCount('patient_reviews', 1);
        $this->expectException(QueryException::class);
        DB::table('patient_reviews')->delete();
    }
}

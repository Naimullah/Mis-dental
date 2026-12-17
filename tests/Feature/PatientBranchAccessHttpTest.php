<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\SyntheticPatientBranchAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

final class PatientBranchAccessHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_setting_revocation_and_fresh_regrant_take_effect_in_the_same_session(): void
    {
        [$patient, $destination, $actor, $home, $access] = $this->fixture();
        $this->actingAs($actor)->get($home)->assertOk();
        $this->get($destination)->assertNotFound();
        $this->setCrossBranchAccess($patient, $actor, true);
        $this->get($destination)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($destination.'/edit')->assertOk();
        $this->put($destination, ['occupation' => 'Synthetic technician'])->assertRedirect($destination);
        $this->assertSame('Synthetic technician', $patient->refresh()->occupation);
        $this->setCrossBranchAccess($patient, $actor, false);
        $this->get($destination)->assertNotFound();
        $this->get($home)->assertOk();
        $this->assertSame(3, PatientBranchAccess::query()->where('patient_id', $patient->id)->count());
        $this->setCrossBranchAccess($patient, $actor, true);
        $this->get($destination)->assertOk();
        $this->get($access.'?status=expired')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('clinic/patients/branch-access')->has('grants.data', 1)->where('grants.data.0.status', 'expired'));

        $grant = PatientBranchAccess::query()->where('patient_id', $patient->id)->effective()->sole();
        $before = $grant->getRawOriginal();
        $this->patch($access.'/'.$grant->id)->assertRedirect($access);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'patient_branch_access.revoked', 'entity_id' => (string) $grant->id, 'actor_id' => $actor->id,
        ]);
        $event = AuditLog::query()->where('action', 'patient_branch_access.revoked')->sole();
        $this->assertTrue(app(AuditTrail::class)->verify($event));
        $this->get($destination)->assertNotFound();
        $this->get($destination.'/edit')->assertNotFound();
        $this->putJson($destination, ['occupation' => 'Denied change'])->assertNotFound();
        $this->get($home)->assertOk();
        $this->patchJson($access.'/'.$grant->id)->assertForbidden();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'patient_branch_access.revoked')->count());

        $payload = ['patient_id' => $patient->id, 'branch_id' => $grant->branch_id, 'grant_basis' => 'manual_approval',
            'purpose' => 'care', 'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z')];
        $this->post($access, $payload)->assertRedirect($access);
        $this->postJson($access, $payload)->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $replacement = PatientBranchAccess::query()->where('patient_id', $patient->id)->effective()->sole();
        $this->assertNotSame($grant->id, $replacement->id);
        $this->assertSame('revoked', $grant->refresh()->grant_status);
        $this->assertSame($actor->id, $grant->revoked_by);
        $this->assertNotNull($grant->revoked_at);
        $this->assertSame(array_diff_key($before, array_flip(['grant_status', 'revoked_by', 'revoked_at'])),
            array_diff_key($grant->getRawOriginal(), array_flip(['grant_status', 'revoked_by', 'revoked_at'])));
        $this->get($destination)->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_branch_access.granted', 'entity_id' => (string) $replacement->id]);

        DB::table('role_permissions')->where('permission_id', Permission::query()->where('code', Permission::VIEW_PATIENTS)->value('id'))->delete();
        $this->get($destination)->assertForbidden();
    }

    public function test_enabled_clinic_still_requires_an_exact_current_grant_and_eligible_actor_and_branch(): void
    {
        [$patient, $destination, $actor] = $this->fixture();
        $this->setCrossBranchAccess($patient, $actor, true);
        $grant = PatientBranchAccess::query()->where('patient_id', $patient->id)->effective()->sole();
        $branch = $grant->branch;
        $home = $patient->registrationBranch;
        $otherPatient = Patient::factory()->registeredAt($home, $actor, 'PT-000002')->create();
        $foreignPatient = Patient::query()->where('clinic_id', '!=', $patient->clinic_id)->sole();
        $this->get(route('clinic.patients.show', [$patient->clinic_id, $branch, $otherPatient]))->assertNotFound();
        $this->get(route('clinic.patients.show', [$patient->clinic_id, $branch, $foreignPatient]))->assertNotFound();
        $this->get($destination)->assertOk();

        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'suspended']);
        $this->get($destination)->assertForbidden();
        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'active']);
        DB::table('patients')->where('id', $patient->id)->update(['status' => 'inactive']);
        $this->get($destination)->assertNotFound();
        DB::table('patients')->where('id', $patient->id)->update(['status' => 'active']);

        $grant->forceFill(['grant_status' => 'revoked', 'revoked_at' => now('UTC'), 'revoked_by' => $actor->id])->saveOrFail();
        $factory = PatientBranchAccess::factory()->forContext($patient, $branch, $actor);
        $expired = $factory->create([
            'grant_basis' => 'registration', 'purpose' => 'registration',
            'granted_at' => now('UTC')->subDays(2), 'expires_at' => now('UTC')->subDay(),
        ]);
        $this->get($destination)->assertNotFound();
        $expired->forceFill(['grant_status' => 'expired'])->saveOrFail();
        PatientBranchAccess::factory()->forContext($patient, $home, $actor)->create();
        $this->get($destination)->assertNotFound();
        $factory->create(['granted_at' => now('UTC')->addHour(), 'expires_at' => now('UTC')->addDay()]);
        $this->get($destination)->assertNotFound();
        DB::table('users')->where('id', $actor->id)->update(['is_active' => false]);
        $this->getJson($destination)->assertForbidden();
    }

    public function test_home_revocation_exception_does_not_expose_destination_or_foreign_rows(): void
    {
        [$patient, $destination, $actor, $home, $access] = $this->fixture();
        $grant = PatientBranchAccess::query()->where('patient_id', $patient->id)->effective()->sole();
        $foreign = PatientBranchAccess::query()->where('clinic_id', '!=', $patient->clinic_id)->effective()->sole();
        DB::table('user_branch_memberships')->where('branch_id', $grant->branch_id)->update(['status' => 'suspended']);

        $this->actingAs($actor)->get($home)->assertOk();
        $this->get($destination)->assertForbidden();
        $this->get($access)->assertInertia(fn (AssertableInertia $page) => $page->has('grants.data', 0)->has('destinations', 0));
        $this->patchJson($access.'/'.$foreign->id)->assertForbidden();
        $this->postJson($access, [
            'patient_id' => $patient->id, 'branch_id' => $foreign->branch_id,
            'grant_basis' => 'manual_approval', 'purpose' => 'care', 'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
        ])->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->patch($access.'/'.$grant->id)->assertRedirect($access);
        $this->assertSame('revoked', $grant->refresh()->grant_status);
        $this->assertSame('active', $foreign->refresh()->grant_status);
    }

    public function test_history_search_sort_and_pagination_remain_patient_scoped(): void
    {
        [$patient, , $actor, , $access] = $this->fixture();
        $first = PatientBranchAccess::query()->where('patient_id', $patient->id)
            ->where('grant_status', 'revoked')->sole();
        $active = PatientBranchAccess::query()->where('patient_id', $patient->id)->effective()->sole();
        $revocation = ['grant_status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now('UTC')];
        $active->forceFill($revocation)->saveOrFail();
        $factory = PatientBranchAccess::factory()->forContext($patient, $active->branch, $actor);
        foreach (range(1, 20) as $number) {
            $factory->create()->forceFill([...$revocation, 'revoked_at' => now('UTC')])->saveOrFail();
        }

        $this->actingAs($actor)->get($access.'?status=revoked&sort=asc')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('grants.data', 20)->where('grants.data.0.id', $first->id)
            ->where('grants.next_page_url', fn (string $url) => str_contains($url, 'status=revoked') && str_contains($url, 'page=2')));
        $this->get($access.'?status=revoked&sort=asc&page=2')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('grants.data', 2)->where('grants.next_page_url', null));
        $this->get($access.'?q='.$first->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('grants.data', 1)->where('grants.data.0.id', $first->id));
    }

    private function fixture(): array
    {
        $this->withoutVite();
        $this->seed(SyntheticPatientBranchAccessSeeder::class);
        $clinic = Clinic::query()->where('code', 'GRANT-FIXTURE')->firstOrFail();
        $actor = User::query()->where('email', 'grant-fixture@example.test')->firstOrFail();
        $patient = Patient::query()->where('clinic_id', $clinic->id)->sole();
        $home = route('clinic.patients.show', [$clinic, $patient->registered_at_branch_id, $patient]);
        $destination = route('clinic.patients.show', [$clinic, $clinic->branches()->where('code', 'DEST')->firstOrFail(), $patient]);

        return [$patient, $destination, $actor, $home, $home.'/branch-access'];
    }

    private function setCrossBranchAccess(Patient $patient, User $actor, bool $enabled): void
    {
        $manager = User::factory()->create();
        config(['role-permissions.owner_user_id' => $manager->id]);
        $path = route('platform.tenants.clinic-settings.update', $patient->clinic_id);
        $this->actingAs($manager)->put($path, [
            'online_booking_enabled' => false, 'patient_portal_enabled' => false,
            'appointment_buffer_minutes' => 0, 'default_dental_numbering_code' => 'fdi',
            'default_paper_size' => 'A4', 'cross_branch_patient_access_enabled' => $enabled,
        ])->assertRedirect($path);
        $this->actingAs($actor);
    }
}

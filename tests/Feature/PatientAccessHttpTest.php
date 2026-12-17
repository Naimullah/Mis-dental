<?php

namespace Tests\Feature;

use App\Enums\PatientStatus;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientAccessEvent;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PatientAccessHttpTest extends TestCase
{
    use RefreshDatabase;

    private const FAILURE = 'Patient access could not be recorded, so the request was not completed. Try again.';

    private int $seen = 0;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_profile_editor_and_update_are_each_journalled_once(): void
    {
        [$staff, $branch, $patient, $base, $url] = $this->context();
        $this->actingAs($staff);

        $this->get($url)->assertOk();
        $this->assertSame([['patient_viewed', 'allowed']], $this->takeEvents());
        $this->get($url.'/edit')->assertOk();
        $this->assertSame([['patient_editor_opened', 'allowed']], $this->takeEvents());
        $this->put($url, ['occupation' => 'Synthetic technician'])->assertRedirect($url);
        $this->assertSame([['patient_demographics_updated', 'allowed']], $this->takeEvents());
        // Nothing changes, but the decision to allow the update was still made.
        $this->put($url, ['occupation' => 'Synthetic technician'])->assertRedirect($url);
        $this->assertSame([['patient_demographics_updated', 'allowed']], $this->takeEvents());

        $event = PatientAccessEvent::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([$branch->id, $patient->id, $staff->id], [$event->branch_id, $event->patient_id, $event->user_id]);
        $log = AuditLog::query()->where('entity_type', 'patient_access_event')->where('entity_id', (string) $event->id)->sole();
        $this->assertTrue(app(AuditTrail::class)->verify($log));
    }

    public function test_listing_registration_and_invalid_input_are_not_journalled(): void
    {
        [$staff, , , $base, $url] = $this->context();
        $this->actingAs($staff);

        $this->get($base)->assertOk();
        $this->get('/patient-registry')->assertRedirect($base);
        $this->get($base.'/register')->assertOk();
        $this->from($url.'/edit')->put($url, ['first_name' => ''])->assertSessionHasErrors('first_name');
        $this->from($url.'/edit')->put($url, ['unexpected' => 'value'])->assertSessionHasErrors('request');
        $this->assertSame([], $this->takeEvents());
    }

    public function test_refusals_about_a_patient_of_this_clinic_are_journalled_with_the_same_response(): void
    {
        [, $branch, $patient, , $url] = $this->context();
        [$viewer] = $this->staff(50, $branch->id, [Permission::VIEW_PATIENTS]);
        $this->actingAs($viewer)->get($url.'/edit')->assertForbidden();
        $this->assertSame([['patient_editor_opened', 'denied']], $this->takeEvents());
        $this->putJson($url, ['last_name' => 'Refused'])->assertForbidden();
        $this->assertSame([['patient_demographics_updated', 'denied']], $this->takeEvents());

        // Registered elsewhere in the clinic, with no grant for this branch.
        [$neighbour, $neighbourBranch] = $this->staff(50, code: 'NEXT');
        $elsewhere = "/clinics/50/branches/{$neighbourBranch->id}/patients/{$patient->id}";
        $this->actingAs($neighbour)->get($elsewhere)->assertNotFound();
        $this->assertSame([['patient_viewed', 'denied']], $this->takeEvents());

        // A staff member of this clinic asking through a branch they do not work in.
        $this->get($url)->assertForbidden();
        $this->assertSame([['patient_viewed', 'denied']], $this->takeEvents());
    }

    public function test_a_closed_record_refusal_is_journalled(): void
    {
        [$staff, , $patient, , $url] = $this->context();
        $patient->forceFill(['status' => PatientStatus::Deceased])->saveOrFail();
        $this->actingAs($staff);

        $this->get($url.'/edit')->assertForbidden();
        $this->assertSame([['patient_editor_opened', 'denied']], $this->takeEvents());
        $this->from($url)->put($url, ['occupation' => 'Refused'])->assertSessionHasErrors('status');
        $this->assertSame([['patient_demographics_updated', 'denied']], $this->takeEvents());
    }

    public function test_requests_that_cannot_be_tied_to_the_users_clinic_store_nothing(): void
    {
        [$staff, $branch, $patient, , $url] = $this->context();
        [$foreign, $foreignBranch] = $this->staff(51);
        $foreignBase = "/clinics/51/branches/{$foreignBranch->id}/patients";

        $this->get($url)->assertRedirect();
        $this->actingAs($foreign)->get($url)->assertForbidden();
        $this->get($foreignBase.'/'.$patient->id)->assertNotFound();
        $this->actingAs($staff)->get("/clinics/50/branches/{$foreignBranch->id}/patients/{$patient->id}")->assertNotFound();
        $this->get("/clinics/50/branches/{$branch->id}/patients/999999")->assertNotFound();
        $this->assertSame([], $this->takeEvents());
    }

    public function test_an_access_that_cannot_be_recorded_discloses_and_changes_nothing(): void
    {
        [$staff, $branch, $patient, $base, $url] = $this->context();
        [$viewer] = $this->staff(50, $branch->id, [Permission::VIEW_PATIENTS]);
        DB::unprepared("CREATE TRIGGER test_refuse_event BEFORE INSERT ON patient_access_events BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $this->actingAs($staff);

        foreach ([$url, $url.'/edit'] as $read) {
            $this->get($read)->assertRedirect($base)->assertSessionHasErrors(['request' => self::FAILURE]);
            $this->followingRedirects()->get($read)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('clinic/patients/index')->where('errors.request', self::FAILURE));
        }
        $this->from($url.'/edit')->put($url, ['occupation' => 'Must not be kept'])
            ->assertRedirect($url.'/edit')->assertSessionHasErrors(['request' => self::FAILURE]);

        $this->assertNull($patient->refresh()->getAttribute('occupation'));
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['patient.updated', 'patient_access_event.recorded'])->count());
        // A refusal stays a refusal when it cannot be recorded.
        $this->actingAs($viewer)->get($url.'/edit')->assertForbidden();
        $this->assertSame([], $this->takeEvents());
    }

    /**
     * Events written since the last call.
     *
     * @phpstan-impure
     *
     * @return list<array{string, string}>
     */
    private function takeEvents(): array
    {
        $events = PatientAccessEvent::query()->where('id', '>', $this->seen)->orderBy('id')->get();
        $this->seen = (int) ($events->last()->id ?? $this->seen);

        return array_values($events->map(fn (PatientAccessEvent $event): array => [$event->action->value, $event->result->value])->all());
    }

    /** @return array{User, ClinicBranch, Patient, string, string} */
    private function context(): array
    {
        [$staff, $branch] = $this->staff(50);
        $patient = Patient::factory()->registeredAt($branch, $staff, 'PT-000001')->create();
        $base = "/clinics/50/branches/{$branch->id}/patients";

        return [$staff, $branch, $patient, $base, $base.'/'.$patient->id];
    }

    /**
     * @param  list<string>|null  $permissions
     * @return array{User, ClinicBranch}
     */
    private function staff(int $clinic, ?int $existingBranch = null, ?array $permissions = null, string $code = 'TEST'): array
    {
        $this->ensureClinic($clinic);
        $branch = $existingBranch ?? DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => 'Test branch']);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic, 'branch_id' => $branch, 'user_id' => $staff->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'patient_staff_'.$staff->id, 'name' => 'Patient staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
        ]);
        foreach ($permissions ?? [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::CREATE_PATIENTS, Permission::UPDATE_PATIENTS] as $permissionCode) {
            $permission = Permission::query()->where('code', $permissionCode)->first() ?? Permission::factory()->create(['code' => $permissionCode]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert([
            'membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id,
        ]);

        return [$staff, ClinicBranch::query()->findOrFail($branch)];
    }
}

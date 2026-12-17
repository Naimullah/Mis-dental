<?php

namespace Tests\Feature;

use App\Models\Appointments\Appointment;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\DentistSchedules\DentistSchedule;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AppointmentAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_APPOINTMENTS, Permission::CREATE_APPOINTMENTS, Permission::UPDATE_APPOINTMENTS, Permission::CANCEL_APPOINTMENTS,
        Permission::ARCHIVE_APPOINTMENTS, Permission::RESTORE_APPOINTMENTS, Permission::REASON_APPOINTMENTS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A Monday at least ten days away, as a date. */
    private function monday(int $weeks = 0): string
    {
        return Carbon::now('UTC')->addDays(10)->next(Carbon::MONDAY)->addWeeks($weeks)->toDateString();
    }

    private function url(ClinicBranch $branch, string $suffix = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/appointments{$suffix}";
    }

    private function newBranch(int $clinic, string $status = 'draft'): ClinicBranch
    {
        $this->ensureClinic($clinic);

        return ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'B'.random_int(10, 99999), 'name' => 'Test branch', 'status' => $status]));
    }

    /** @return array{0: User, 1: ClinicBranch} */
    private function staff(int $clinic, ?array $permissions = null, ?ClinicBranch $branch = null): array
    {
        $branch ??= $this->newBranch($clinic);
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId(['code' => 'appt_'.$user->id, 'name' => 'Appointment staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);

        return [$user, $branch];
    }

    private function dentist(int $clinic, ?ClinicBranch $branch, string $status = 'active', string $no = 'D-1'): int
    {
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $type = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DDS'])->value('id')
            ?? DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DDS', 'name' => 'Dentist license', 'applies_to' => 'practitioner']);
        $department = DB::table('departments')->where('clinic_id', $clinic)->value('id') ?? DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dental']);
        $position = DB::table('positions')->where('clinic_id', $clinic)->value('id') ?? DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Dentist']);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => $no, 'department_id' => $department,
            'position_id' => $position, 'first_name' => 'Zahra'.$no, 'last_name' => 'Ahmadi', 'hire_date' => '2026-01-01',
            'employment_type' => 'permanent', 'status' => 'active']);
        $dentist = DB::table('dentists')->insertGetId(['clinic_id' => $clinic, 'employee_id' => $employee, 'professional_registration_no' => 'REG-'.$no,
            'license_country_code' => 'AF', 'license_type_id' => $type, 'professional_status' => $status]);
        if ($branch !== null) {
            DB::table('dentist_branch_assignments')->insert(['clinic_id' => $clinic, 'dentist_id' => $dentist, 'branch_id' => $branch->id, 'starts_on' => '2026-01-01', 'status' => 'active']);
            DentistSchedule::factory()->forDentist($clinic, $branch->id, $dentist)->active()->state(['effective_from' => '2026-01-01'])->create();
        }

        return $dentist;
    }

    private function patient(int $clinic, ClinicBranch $branch, string $no = 'PT-000001', string $status = 'active'): int
    {
        $user = User::factory()->create()->id;
        $now = now()->format('Y-m-d H:i:s');

        $id = DB::table('patients')->insertGetId(['clinic_id' => $clinic, 'patient_no' => $no, 'registered_at_branch_id' => $branch->id,
            'first_name' => 'Demo', 'last_name' => 'Patient'.$no, 'birth_date_precision' => 'unknown', 'status' => 'active',
            'created_by' => $user, 'created_at' => $now, 'updated_at' => $now]);
        if ($status !== 'active') {
            DB::table('patients')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    private function service(int $clinic, int $minutes = 30, bool $active = true, string $code = 'SVC'): int
    {
        return DB::table('clinic_services')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'display_name' => 'Service '.$code,
            'default_duration_minutes' => $minutes, 'is_active' => $active ? 1 : 0]);
    }

    private function room(int $clinic, ClinicBranch $branch, string $code = 'ROOM-01', bool $active = true): int
    {
        return DB::table('clinic_rooms')->insertGetId(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'code' => $code, 'name' => 'Room',
            'room_type' => 'TREATMENT', 'is_active' => $active ? 1 : 0]);
    }

    /** @return array<string, mixed> */
    private function input(int $patient, int $dentist, int $service, string $time = '08:00', array $override = []): array
    {
        return $override + ['patient_id' => $patient, 'dentist_id' => $dentist, 'clinic_service_id' => $service, 'source' => 'staff', 'status' => 'confirmed',
            'starts_at_local' => $this->monday().' '.$time];
    }

    /** Update input: the fixed patient, source and status are not sent. @return array<string, mixed> */
    private function edit(int $patient, int $dentist, int $service, string $time = '08:00', array $override = []): array
    {
        return array_diff_key($this->input($patient, $dentist, $service, $time, $override), ['patient_id' => 1, 'source' => 1, 'status' => 1]);
    }

    /** @return array{0: User, 1: ClinicBranch, 2: int, 3: int, 4: int} user, branch, patient, dentist, service */
    private function world(int $clinic = 41): array
    {
        [$user, $branch] = $this->staff($clinic);

        return [$user, $branch, $this->patient($clinic, $branch), $this->dentist($clinic, $branch), $this->service($clinic)];
    }

    public function test_lifecycle_moves_only_by_named_actions_and_is_audited_without_the_reason(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00', ['status' => 'pending', 'reason' => 'SECRET toothache']))->assertRedirect();
        $appointment = Appointment::query()->firstOrFail();
        $id = $appointment->id;
        $this->assertSame('AP-000001', $appointment->appointment_no);
        $this->assertSame('pending', $appointment->status->value);
        $this->assertNotNull($appointment->pending_expires_at);
        $this->assertSame($this->monday().' 08:30:00', $appointment->ends_at->format('Y-m-d H:i:s'));

        $this->patchJson($this->url($branch, "/$id/start"))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($this->url($branch, "/$id/complete"))->assertUnprocessable();
        $this->patchJson($this->url($branch, "/$id/expire"))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($this->url($branch, "/$id/confirm"))->assertRedirect();
        $this->assertNull($appointment->fresh()->pending_expires_at);
        $this->patchJson($this->url($branch, "/$id/confirm"))->assertUnprocessable();
        $this->patchJson($this->url($branch, "/$id/no-show"))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($this->url($branch, "/$id/arrive"))->assertRedirect();
        $this->putJson($this->url($branch, "/$id"), $this->edit($patient, $dentist, $service, '09:00', ['reason' => 'New reason']))->assertUnprocessable();
        $this->patchJson($this->url($branch, "/$id/start"))->assertRedirect();
        $this->patchJson($this->url($branch, "/$id/cancel"))->assertUnprocessable();
        $this->patchJson($this->url($branch, "/$id/complete"))->assertRedirect();
        $this->patchJson($this->url($branch, "/$id/arrive"))->assertUnprocessable();
        $this->patchJson($this->url($branch, "/$id/archive"))->assertUnprocessable()->assertJsonValidationErrors('appointment');
        $this->assertSame('completed', $appointment->fresh()->status->value);

        $logs = AuditLog::where('entity_type', 'appointment')->orderBy('id')->get();
        $this->assertSame(['created', 'confirmed', 'arrived', 'started', 'completed'], $logs->map(fn ($log) => str_replace('appointment.', '', $log->action))->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        $this->assertStringNotContainsString('SECRET', $dump);
        $this->assertStringNotContainsString('Demo', $dump);
        $this->assertSame('changed', DB::table('audit_log_changes')->where('field', 'reason')->value('new_value'));
    }

    public function test_booking_rules_refuse_bad_times_people_and_resources(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $other = $this->newBranch(41);
        $room = $this->room(41, $branch);
        $this->actingAs($user);
        $post = fn (array $input) => $this->postJson($this->url($branch), $input);

        $post($this->input($patient, $dentist, $service, '08:00', ['room_id' => $room]))->assertRedirect();
        $post($this->input($patient, $dentist, $service, '08:00'))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post($this->input($patient, $dentist, $service, '08:15'))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post($this->input($patient, $dentist, $service, '12:00'))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post($this->input($patient, $dentist, $service, '11:30', ['duration_minutes' => 60]))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post($this->input($patient, $dentist, $service, '08:00', ['starts_at_local' => now()->subDay()->format('Y-m-d H:i')]))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post($this->input($patient, $dentist, $service, '09:00', ['starts_at_local' => Carbon::parse($this->monday())->addDay()->format('Y-m-d').' 09:00']))->assertUnprocessable();
        $post($this->input($patient, $this->dentist(41, null, 'active', 'D-2'), $service, '09:00'))->assertUnprocessable()->assertJsonValidationErrors('dentist_id');
        $post($this->input($patient, $this->dentist(41, $branch, 'inactive', 'D-3'), $service, '09:00'))->assertUnprocessable()->assertJsonValidationErrors('dentist_id');
        $post($this->input($patient, $dentist, $this->service(41, 30, false, 'OFF'), '09:00'))->assertUnprocessable()->assertJsonValidationErrors('clinic_service_id');
        $this->ensureClinic(42);
        $post($this->input($patient, $dentist, $this->service(42, 30, true, 'OTHER'), '09:00'))->assertUnprocessable()->assertJsonValidationErrors('clinic_service_id');
        $post($this->input($this->patient(41, $other, 'PT-000002'), $dentist, $service, '09:00'))->assertUnprocessable()->assertJsonValidationErrors('patient_id');
        $post($this->input($this->patient(41, $branch, 'PT-000003', 'inactive'), $dentist, $service, '09:00'))->assertUnprocessable()->assertJsonValidationErrors('patient_id');
        $post($this->input($patient, $dentist, $service, '09:00', ['room_id' => $this->room(41, $other, 'ROOM-X')]))->assertUnprocessable()->assertJsonValidationErrors('room_id');
        $post($this->input($patient, $dentist, $service, '09:00', ['room_id' => $this->room(41, $branch, 'ROOM-OFF', false)]))->assertUnprocessable()->assertJsonValidationErrors('room_id');
        $second = $this->dentist(41, $branch, 'active', 'D-4');
        $post($this->input($patient, $second, $service, '08:00', ['room_id' => $room]))->assertUnprocessable()->assertJsonValidationErrors('room_id');
        $post($this->input($patient, $second, $service, '08:00'))->assertRedirect();
        $post($this->input($patient, $dentist, $service, '08:30'))->assertRedirect();

        DB::table('branch_settings')->insert(['clinic_id' => 41, 'branch_id' => $branch->id, 'booking_buffer_minutes' => 30]);
        $post($this->input($patient, $dentist, $service, '09:00'))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post($this->input($patient, $dentist, $service, '09:30'))->assertRedirect();

        foreach (['patient_id' => 99999, 'unknown' => 'x', 'status' => 'completed', 'source' => 'online'] as $field => $value) {
            $post([$field => $value] + $this->input($patient, $dentist, $service, '10:30'))->assertUnprocessable();
        }
        $post($this->input($patient, $dentist, $service, '10:30', ['reason' => str_repeat('a', 2001)]))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame(4, Appointment::count());
    }

    public function test_walk_in_starts_now_arrived_and_still_cannot_overlap(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user);
        $walkIn = ['patient_id' => $patient, 'dentist_id' => $dentist, 'clinic_service_id' => $service, 'source' => 'walk_in'];
        $this->postJson($this->url($branch), $walkIn + ['starts_at_local' => $this->monday().' 08:00'])->assertUnprocessable();
        $this->postJson($this->url($branch), $walkIn + ['status' => 'confirmed'])->assertUnprocessable();
        $this->postJson($this->url($branch), $walkIn)->assertRedirect();
        $row = Appointment::query()->firstOrFail();
        $this->assertSame('arrived', $row->status->value);
        $this->assertSame('walk_in', $row->source->value);
        $this->assertLessThanOrEqual(120, abs($row->starts_at->diffInSeconds(now(), true)));
        $this->postJson($this->url($branch), $walkIn + ['patient_id' => $this->patient(41, $branch, 'PT-000009')])->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
    }

    public function test_lapsed_holds_expire_lazily_and_free_the_time(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user);
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00', ['status' => 'pending', 'hold_minutes' => 5]))->assertRedirect();
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '09:00', ['status' => 'pending', 'hold_minutes' => 5]))->assertRedirect();
        $first = Appointment::query()->orderBy('id')->firstOrFail();
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00'))->assertUnprocessable();

        Carbon::setTestNow(now()->addMinutes(10));
        $this->patchJson($this->url($branch, "/{$first->id}/confirm"))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('expired', $first->fresh()->status->value);
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00'))->assertRedirect();
        $this->getJson($this->url($branch))->assertOk();
        $this->assertSame(['expired', 'expired'], Appointment::query()->where('status', 'expired')->pluck('status')->map->value->all());
        $this->assertSame(2, AuditLog::where('action', 'appointment.expired')->count());
    }

    public function test_reschedule_cancel_archive_and_restore(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user);
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00'))->assertRedirect();
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '09:00'))->assertRedirect();
        [$a, $b] = Appointment::query()->orderBy('id')->pluck('id')->all();

        $this->putJson($this->url($branch, "/$a"), $this->edit($patient, $dentist, $service, '09:00'))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $this->putJson($this->url($branch, "/$a"), ['patient_id' => $patient] + $this->input($patient, $dentist, $service, '10:00'))->assertUnprocessable();
        $this->putJson($this->url($branch, "/$a"), array_diff_key($this->input($patient, $dentist, $service, '10:00', ['reason' => 'moved']), ['patient_id' => 1, 'source' => 1, 'status' => 1]))->assertRedirect();
        $this->assertSame($this->monday().' 10:00:00', Appointment::findOrFail($a)->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('moved', Appointment::findOrFail($a)->getRawOriginal('reason'));

        $this->patchJson($this->url($branch, "/$a/archive"))->assertUnprocessable();
        $this->patchJson($this->url($branch, "/$a/cancel"))->assertRedirect();
        $this->patchJson($this->url($branch, "/$a/cancel"))->assertUnprocessable();
        $this->putJson($this->url($branch, "/$a"), array_diff_key($this->input($patient, $dentist, $service, '10:30'), ['patient_id' => 1, 'source' => 1, 'status' => 1]))->assertUnprocessable();
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '10:00'))->assertRedirect();
        $this->patchJson($this->url($branch, "/$a/archive"))->assertRedirect();
        $this->patchJson($this->url($branch, "/$a/archive"))->assertNotFound();
        $this->getJson($this->url($branch, '?status=archived'))->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson($this->url($branch, "/$a/restore"))->assertRedirect();
        $this->assertSame('cancelled', Appointment::findOrFail($a)->status->value);
        $this->patchJson($this->url($branch, "/$a/restore"))->assertNotFound();
        $this->assertSame(['created', 'created', 'updated', 'cancelled', 'created', 'archived', 'restored'],
            AuditLog::where('entity_type', 'appointment')->orderBy('id')->get()->map(fn ($log) => str_replace('appointment.', '', $log->action))->all());
        $this->assertNotNull($b);
    }

    public function test_listing_shows_branch_local_times_filters_and_hides_the_reason_without_permission(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        DB::table('clinic_branches')->where('id', $branch->id)->update(['time_zone' => 'Asia/Kabul']);
        $this->actingAs($user);
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00', ['reason' => 'Secret pain']))->assertRedirect();
        $this->assertSame($this->monday().' 03:30:00', Appointment::firstOrFail()->starts_at->format('Y-m-d H:i:s'));

        $row = $this->getJson($this->url($branch, '?date='.$this->monday().'&q=AP-0'))->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame($this->monday().' 08:00', $row['starts_at_local']);
        $this->assertSame('Secret pain', $row['reason']);
        $this->assertSame('Service SVC', $row['service_name']);
        $this->getJson($this->url($branch, '?date='.Carbon::parse($this->monday())->addDay()->toDateString()))->assertJsonCount(0, 'data');
        $this->getJson($this->url($branch, '?status=confirmed&sort=patient&dir=desc'))->assertOk();
        $this->getJson($this->url($branch, '?status=bogus'))->assertUnprocessable();

        [$reader] = $this->staff(41, [Permission::VIEW_APPOINTMENTS], $branch);
        $payload = $this->actingAs($reader)->getJson($this->url($branch))->assertOk();
        $this->assertArrayNotHasKey('reason', $payload->json('data.0'));
        $this->assertStringNotContainsString('Secret', $payload->getContent());
        $this->getJson($this->url($branch, '/options'))->assertForbidden();
    }

    public function test_reason_needs_its_own_permission_and_actions_need_theirs(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00'))->assertRedirect();
        $id = Appointment::firstOrFail()->id;
        $body = array_diff_key($this->input($patient, $dentist, $service, '09:00'), ['patient_id' => 1, 'source' => 1, 'status' => 1]);

        $matrix = [
            [Permission::CREATE_APPOINTMENTS, 'postJson', '', $this->input($patient, $dentist, $service, '10:00')],
            [Permission::UPDATE_APPOINTMENTS, 'putJson', "/$id", $body],
            [Permission::UPDATE_APPOINTMENTS, 'patchJson', "/$id/confirm", []],
            [Permission::CANCEL_APPOINTMENTS, 'patchJson', "/$id/cancel", []],
            [Permission::ARCHIVE_APPOINTMENTS, 'patchJson', "/$id/archive", []],
            [Permission::RESTORE_APPOINTMENTS, 'patchJson', "/$id/restore", []],
        ];
        foreach ($matrix as [$needed, $method, $suffix, $payload]) {
            [$limited] = $this->staff(41, array_values(array_diff(self::ALL, [$needed])), $branch);
            $this->actingAs($limited)->{$method}($this->url($branch, $suffix), $payload)->assertForbidden();
            [$bare] = $this->staff(41, [$needed], $branch);
            $this->actingAs($bare)->{$method}($this->url($branch, $suffix), $payload)->assertForbidden();
        }

        [$noReason] = $this->staff(41, array_values(array_diff(self::ALL, [Permission::REASON_APPOINTMENTS])), $branch);
        $this->actingAs($noReason)->postJson($this->url($branch), $this->input($patient, $dentist, $service, '10:00', ['reason' => 'x']))->assertForbidden();
        $this->putJson($this->url($branch, "/$id"), $body + ['reason' => 'x'])->assertForbidden();
        $this->putJson($this->url($branch, "/$id"), array_diff_key($body, ['x' => 1]))->assertRedirect();
        $this->assertNull(Appointment::findOrFail($id)->getRawOriginal('reason'));
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '10:00'))->assertRedirect();
        $this->assertSame(2, Appointment::count());
    }

    public function test_access_is_branch_and_clinic_scoped_and_guests_are_refused(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service))->assertRedirect();
        $id = Appointment::firstOrFail()->id;
        $siblingBranch = $this->newBranch(41);
        [$otherClinicUser, $otherBranch] = $this->staff(42);

        $this->getJson($this->url($siblingBranch))->assertForbidden();
        $this->patchJson($this->url($siblingBranch, "/$id/cancel"))->assertForbidden();
        $this->actingAs($otherClinicUser)->getJson($this->url($branch))->assertForbidden();
        $this->patchJson("/clinics/42/branches/{$otherBranch->id}/appointments/$id/cancel")->assertNotFound();
        $this->getJson("/clinics/42/branches/{$branch->id}/appointments")->assertNotFound();
        $this->assertSame('confirmed', Appointment::findOrFail($id)->status->value);

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson($this->url($branch))->assertUnauthorized();
        $this->postJson($this->url($branch), [])->assertUnauthorized();
        $this->deleteJson($this->url($branch, "/$id"))->assertStatus(405);
        $this->actingAs($user)->getJson($this->url($branch))->assertHeader('Cache-Control');
        $this->assertStringContainsString('no-store', $this->getJson($this->url($branch))->headers->get('Cache-Control'));
    }

    public function test_options_list_only_branch_visible_choices_and_audit_failure_rolls_back_a_booking(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $other = $this->newBranch(41);
        $this->patient(41, $other, 'PT-000002');
        $this->room(41, $branch);
        $this->room(41, $other, 'ROOM-X');
        $options = $this->actingAs($user)->getJson($this->url($branch, '/options'))->assertOk()->json();
        $this->assertCount(1, $options['patients']);
        $this->assertCount(1, $options['dentists']);
        $this->assertCount(1, $options['rooms']);
        $this->assertSame('ROOM-01', $options['rooms'][0]['code']);
        $this->getJson($this->url($branch, '/options?q=zzz'))->assertOk()->assertJsonCount(0, 'patients');

        DB::unprepared("CREATE TRIGGER fail_appointment_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'appointment.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->postJson($this->url($branch), $this->input($patient, $dentist, $service));
            $this->fail('Expected the audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, Appointment::count());
            $this->assertSame(0, DB::table('appointment_number_sequences')->count());
        }
    }

    public function test_the_browser_page_gets_branch_time_zone_abilities_and_the_sidebar_flag(): void
    {
        [$user, $branch] = $this->world();
        $this->actingAs($user)->get($this->url($branch))->assertInertia(fn (Assert $page) => $page
            ->component('clinic/appointments/index')
            ->where('branch.time_zone', 'UTC')
            ->where('abilities', ['create' => true, 'update' => true, 'cancel' => true, 'archive' => true, 'restore' => true, 'reason' => true])
            ->has('options.dentists', 1)
            ->where('base', $this->url($branch))
            ->where('can.appointmentsView', true));
        [$reader] = $this->staff(41, [Permission::VIEW_APPOINTMENTS], $branch);
        $this->actingAs($reader)->get($this->url($branch))->assertInertia(fn (Assert $page) => $page
            ->where('abilities.create', false)->where('abilities.reason', false)->where('options.patients', []));
    }

    public function test_a_room_used_by_an_appointment_cannot_be_archived(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $room = $this->room(41, $branch);
        [$admin] = $this->staff(41, [Permission::VIEW_CLINIC_ROOMS, Permission::ARCHIVE_CLINIC_ROOMS], $branch);
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00', ['room_id' => $room]))->assertRedirect();
        DB::table('clinic_rooms')->where('id', $room)->update(['is_active' => 0]);

        $roomUrl = "/clinics/41/branches/{$branch->id}/rooms/{$room}/archive";
        $this->actingAs($admin)->patchJson($roomUrl)->assertUnprocessable()->assertJsonValidationErrors('room');
        $this->assertNull(DB::table('clinic_rooms')->where('id', $room)->value('deleted_at'));
    }
}

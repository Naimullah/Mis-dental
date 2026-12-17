<?php

namespace Tests\Feature;

use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentEvent;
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

class AppointmentEventAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_APPOINTMENTS, Permission::CREATE_APPOINTMENTS, Permission::UPDATE_APPOINTMENTS, Permission::CANCEL_APPOINTMENTS,
        Permission::ARCHIVE_APPOINTMENTS, Permission::RESTORE_APPOINTMENTS, Permission::REASON_APPOINTMENTS, Permission::VIEW_APPOINTMENT_EVENTS,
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

    private function ev(ClinicBranch $branch, string $query = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/appointment-events{$query}";
    }

    /** @return list<array{0: ?string, 1: string}> previous and new status of the appointment's events, oldest first */
    private function chain(int $appointment): array
    {
        return DB::table('appointment_events')->where('appointment_id', $appointment)->orderBy('id')->get(['previous_status', 'new_status'])
            ->map(fn ($row) => [$row->previous_status, $row->new_status])->all();
    }

    public function test_every_booking_and_move_writes_an_event_and_a_signed_audit_without_the_note(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00', ['status' => 'pending']))->assertRedirect();
        $id = Appointment::firstOrFail()->id;
        foreach (['confirm', 'arrive', 'start', 'complete'] as $action) {
            $this->patchJson($this->url($branch, "/$id/$action"))->assertRedirect();
        }
        $this->assertSame([[null, 'pending'], ['pending', 'confirmed'], ['confirmed', 'arrived'], ['arrived', 'in_treatment'], ['in_treatment', 'completed']], $this->chain($id));

        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '09:00'))->assertRedirect();
        $second = Appointment::query()->orderByDesc('id')->firstOrFail()->id;
        $this->patchJson($this->url($branch, "/$second/cancel"), ['note' => 'SECRET called to cancel'])->assertRedirect();
        $this->assertSame([[null, 'confirmed'], ['confirmed', 'cancelled']], $this->chain($second));
        $this->assertSame('SECRET called to cancel', DB::table('appointment_events')->where('appointment_id', $second)->orderByDesc('id')->value('note'));

        $logs = DB::table('audit_logs')->where('action', 'appointment_event.created')->get();
        $this->assertCount(7, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify(AuditLog::findOrFail($log->id)));
        }
        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        $this->assertStringNotContainsString('SECRET', $dump);
        $this->assertStringNotContainsString('Demo', $dump);
        $this->assertSame(7, AppointmentEvent::count());
    }

    public function test_lazy_expiry_and_walk_ins_are_recorded_and_notes_are_limited(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user);
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00', ['status' => 'pending', 'hold_minutes' => 5]))->assertRedirect();
        $held = Appointment::firstOrFail()->id;
        Carbon::setTestNow(now()->addMinutes(10));
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00'))->assertRedirect();
        $this->assertSame([[null, 'pending'], ['pending', 'expired']], $this->chain($held));

        $this->postJson($this->url($branch), ['patient_id' => $this->patient(41, $branch, 'PT-000002'), 'dentist_id' => $dentist, 'clinic_service_id' => $service, 'source' => 'walk_in'])->assertRedirect();
        $walk = Appointment::query()->where('source', 'walk_in')->firstOrFail()->id;
        $this->assertSame([[null, 'arrived']], $this->chain($walk));

        $open = Appointment::query()->where('status', 'confirmed')->firstOrFail()->id;
        $this->patchJson($this->url($branch, "/$open/arrive"), ['note' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->patchJson($this->url($branch, "/$open/cancel"), ['note' => str_repeat('a', 501)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->patchJson($this->url($branch, "/$open/cancel"), ['note' => "a\0b"])->assertUnprocessable();
        $this->assertSame('confirmed', Appointment::findOrFail($open)->status->value);

        [$noReason] = $this->staff(41, array_values(array_diff(self::ALL, [Permission::REASON_APPOINTMENTS])), $branch);
        $this->actingAs($noReason)->patchJson($this->url($branch, "/$open/cancel"), ['note' => 'x'])->assertForbidden();
        $this->assertSame('confirmed', Appointment::findOrFail($open)->status->value);
        $this->patchJson($this->url($branch, "/$open/cancel"))->assertRedirect();
        $this->assertSame([[null, 'confirmed'], ['confirmed', 'cancelled']], $this->chain($open));
        $this->assertNull(DB::table('appointment_events')->where('appointment_id', $open)->orderByDesc('id')->value('note'));
    }

    public function test_archived_appointments_keep_and_show_their_history_and_a_failed_event_audit_rolls_back(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service))->assertRedirect();
        $id = Appointment::firstOrFail()->id;
        $this->patchJson($this->url($branch, "/$id/cancel"))->assertRedirect();
        $this->patchJson($this->url($branch, "/$id/archive"))->assertRedirect();
        $this->assertNotNull(Appointment::withTrashed()->findOrFail($id)->deleted_at);
        $this->getJson($this->ev($branch))->assertOk()->assertJsonCount(2, 'data');
        $this->patchJson($this->url($branch, "/$id/restore"))->assertRedirect();
        $this->assertSame([[null, 'confirmed'], ['confirmed', 'cancelled']], $this->chain($id));

        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '09:00'))->assertRedirect();
        $open = Appointment::query()->where('status', 'confirmed')->firstOrFail()->id;
        $before = AppointmentEvent::count();
        DB::unprepared("CREATE TRIGGER fail_event_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'appointment_event.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->patchJson($this->url($branch, "/$open/arrive"));
            $this->fail('Expected the audit failure.');
        } catch (\Throwable) {
            $this->assertSame('confirmed', Appointment::findOrFail($open)->status->value);
            $this->assertSame($before, AppointmentEvent::count());
        }
    }

    public function test_the_timeline_lists_filters_sorts_pages_and_hides_notes_without_permission(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        DB::table('clinic_branches')->where('id', $branch->id)->update(['time_zone' => 'Asia/Kabul']);
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:00'))->assertRedirect();
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '09:00'))->assertRedirect();
        [$a, $b] = Appointment::query()->orderBy('id')->pluck('id')->all();
        $this->patchJson($this->url($branch, "/$a/cancel"), ['note' => 'Private note'])->assertRedirect();
        $today = now('Asia/Kabul')->toDateString();

        $all = $this->getJson($this->ev($branch))->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->assertSame('cancelled', $all[0]['new_status']);
        $this->assertSame('confirmed', $all[0]['previous_status']);
        $this->assertSame('Private note', $all[0]['note']);
        $this->assertSame(now('Asia/Kabul')->format('Y-m-d H:i'), $all[0]['occurred_at_local']);
        $this->assertNotEmpty($all[0]['actor_name']);
        $this->assertSame('AP-000001', $all[0]['appointment_no']);

        $this->getJson($this->ev($branch, '?status=cancelled'))->assertJsonCount(1, 'data');
        $this->getJson($this->ev($branch, "?appointment_id=$b"))->assertJsonCount(1, 'data');
        $this->getJson($this->ev($branch, '?actor_id='.$user->id))->assertJsonCount(3, 'data');
        $this->getJson($this->ev($branch, '?actor_id=99999'))->assertJsonCount(0, 'data');
        $this->getJson($this->ev($branch, "?from=$today&to=$today"))->assertJsonCount(3, 'data');
        $this->getJson($this->ev($branch, '?from='.now('Asia/Kabul')->addDay()->toDateString()))->assertJsonCount(0, 'data');
        $this->getJson($this->ev($branch, '?q=AP-000002'))->assertJsonCount(1, 'data');
        $this->getJson($this->ev($branch, '?q=Demo'))->assertJsonCount(3, 'data');
        $this->getJson($this->ev($branch, '?sort=appointment_no&dir=asc'))->assertOk()->assertJsonPath('data.0.appointment_no', 'AP-000001');
        $this->getJson($this->ev($branch, '?per_page=10&page=1'))->assertJsonPath('per_page', 10);
        $this->getJson($this->ev($branch, '?status=bogus'))->assertUnprocessable();
        $this->getJson($this->ev($branch, '?per_page=7'))->assertUnprocessable();
        $this->getJson($this->ev($branch, '?from=2026-12-20&to=2026-12-01'))->assertUnprocessable();

        $this->get($this->ev($branch))->assertInertia(fn (Assert $page) => $page->component('clinic/appointment-events/index')
            ->where('branch.time_zone', 'Asia/Kabul')->where('abilities.note', true)->has('actors', 1)->has('events.data', 3)
            ->where('base', $this->ev($branch))->where('appointmentsUrl', $this->url($branch))->where('can.appointmentEventsView', true));
        $this->get($this->url($branch))->assertInertia(fn (Assert $page) => $page->component('clinic/appointments/index')
            ->where('eventsUrl', $this->ev($branch)));
        $this->get($this->ev($branch, '?appointment_id='.$a))->assertInertia(fn (Assert $page) => $page->where('filters.appointment_id', (string) $a)->has('events.data', 2));

        [$reader] = $this->staff(41, [Permission::VIEW_APPOINTMENTS, Permission::VIEW_APPOINTMENT_EVENTS], $branch);
        $payload = $this->actingAs($reader)->getJson($this->ev($branch))->assertOk();
        $this->assertArrayNotHasKey('note', $payload->json('data.0'));
        $this->assertStringNotContainsString('Private note', $payload->getContent());
    }

    public function test_access_needs_both_view_permissions_and_is_branch_and_clinic_scoped(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service))->assertRedirect();
        $sibling = $this->newBranch(41);
        [$otherUser, $otherBranch] = $this->staff(42);

        foreach ([Permission::VIEW_APPOINTMENT_EVENTS, Permission::VIEW_APPOINTMENTS] as $missing) {
            [$limited] = $this->staff(41, array_values(array_diff(self::ALL, [$missing])), $branch);
            $this->actingAs($limited)->getJson($this->ev($branch))->assertForbidden();
        }
        [$bookingOnly] = $this->staff(41, array_values(array_diff(self::ALL, [Permission::VIEW_APPOINTMENT_EVENTS])), $branch);
        $this->actingAs($bookingOnly)->getJson($this->url($branch))->assertOk();
        $this->get($this->url($branch))->assertInertia(fn (Assert $page) => $page->where('eventsUrl', null));

        $this->actingAs($user)->getJson($this->ev($sibling))->assertForbidden();
        $this->actingAs($otherUser)->getJson($this->ev($branch))->assertForbidden();
        $this->getJson("/clinics/42/branches/{$branch->id}/appointment-events")->assertNotFound();
        $this->assertCount(0, $this->getJson($this->ev($otherBranch))->assertOk()->json('data'));

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson($this->ev($branch))->assertUnauthorized();
        $this->assertStringContainsString('no-store', $this->actingAs($user)->getJson($this->ev($branch))->headers->get('Cache-Control'));
    }

    public function test_no_http_route_can_change_history(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $this->actingAs($user)->postJson($this->url($branch), $this->input($patient, $dentist, $service))->assertRedirect();
        $id = (int) DB::table('appointment_events')->value('id');

        foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
            $this->{$method}($this->ev($branch), ['new_status' => 'completed'])->assertStatus(405);
            $this->{$method}($this->ev($branch, "/$id"), ['new_status' => 'completed'])->assertNotFound();
        }
        $this->assertSame('confirmed', DB::table('appointment_events')->where('id', $id)->value('new_status'));
        $this->assertSame(1, DB::table('appointment_events')->count());
    }
}

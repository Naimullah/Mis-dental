<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\DentistSchedules\DentistSchedule;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BypassesBranchLifecycle;
use Tests\TestCase;

class DentistScheduleAccessTest extends TestCase
{
    use BypassesBranchLifecycle;
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_DENTIST_SCHEDULES, Permission::CREATE_DENTIST_SCHEDULES, Permission::UPDATE_DENTIST_SCHEDULES,
        Permission::ARCHIVE_DENTIST_SCHEDULES, Permission::RESTORE_DENTIST_SCHEDULES,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function day(int $days = 10): string
    {
        return now()->addDays($days)->toDateString();
    }

    /** @return array<string, mixed> */
    private function input(int $dentist, array $override = []): array
    {
        return $override + ['dentist_id' => $dentist, 'weekday' => 1, 'starts_at_local' => '08:00', 'ends_at_local' => '12:00',
            'slot_minutes' => 30, 'effective_from' => $this->day(), 'effective_to' => null, 'room_id' => null];
    }

    private function url(ClinicBranch $branch, string $suffix = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/dentist-schedules{$suffix}";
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
        $role = DB::table('roles')->insertGetId(['code' => 'sched_'.$user->id, 'name' => 'Schedule staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);

        return [$user, $branch];
    }

    /** A dentist of the clinic, assigned (active, open-ended from 2026-01-01) to the branch unless it is null. */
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
        }

        return $dentist;
    }

    private function make(ClinicBranch $branch, int $dentist, array $override = []): DentistSchedule
    {
        return DentistSchedule::factory()->forDentist((int) $branch->clinic_id, $branch->id, $dentist)
            ->state($override + ['effective_from' => $this->day()])->create();
    }

    public function test_branch_time_off_is_authorized_audited_and_private(): void
    {
        [$staff, $branch] = $this->staff(41);
        $dentist = $this->dentist(41, $branch);
        DB::table('clinic_branches')->where('id', $branch->id)->update(['time_zone' => 'Asia/Kabul']);
        $url = $this->url($branch, '/time-off');
        $data = ['dentist_id' => $dentist, 'starts_at_local' => $this->day().'T08:30', 'ends_at_local' => $this->day().'T09:30', 'reason' => 'Private leave'];
        $this->actingAs($staff)->postJson($url, ['ends_at_local' => $data['starts_at_local']] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertRedirect();
        $this->postJson($url, $data)->assertUnprocessable();
        $leave = DB::table('dentist_time_off')->sole();
        $this->assertSame($this->day().' 04:00:00', $leave->starts_at);
        $this->assertSame('pending', $leave->approval_status);
        [$viewer] = $this->staff(41, [Permission::VIEW_DENTIST_SCHEDULES], $branch);
        $this->actingAs($viewer)->patchJson("$url/$leave->id/approved")->assertForbidden();
        $this->actingAs($staff)->patchJson("$url/$leave->id/approved")->assertRedirect();
        $this->withoutVite()->get($this->url($branch))->assertInertia(fn (Assert $page) => $page
            ->where('timeOff.0.approval_status', 'approved')->missing('timeOff.0.reason'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'dentist_time_off.approved', 'branch_id' => $branch->id]);
        $this->assertDatabaseMissing('audit_log_changes', ['new_value' => 'Private leave']);
        $this->patchJson("$url/$leave->id/cancelled")->assertRedirect();
        $this->patchJson("$url/$leave->id/approved")->assertUnprocessable();
    }

    public function test_lifecycle_is_audited_and_signed_and_states_move_only_by_named_actions(): void
    {
        [$staff, $branch] = $this->staff(41);
        $dentist = $this->dentist(41, $branch);
        $this->actingAs($staff)->postJson($this->url($branch), $this->input($dentist))->assertRedirect();
        $schedule = DentistSchedule::query()->firstOrFail();
        $this->assertSame('inactive', $schedule->status->value);
        $this->assertSame(1, $schedule->weekday);
        $id = $schedule->id;

        $this->putJson($this->url($branch, "/$id"), ['starts_at_local' => '09:00', 'ends_at_local' => '11:00', 'slot_minutes' => 20,
            'effective_from' => $this->day(), 'effective_to' => $this->day(100), 'room_id' => null])->assertRedirect();
        $this->putJson($this->url($branch, "/$id"), ['starts_at_local' => '09:00', 'ends_at_local' => '11:00', 'slot_minutes' => 20,
            'effective_from' => $this->day(), 'effective_to' => $this->day(100), 'room_id' => null])->assertRedirect();
        $this->patchJson($this->url($branch, "/$id/activate"))->assertRedirect();
        $this->patchJson($this->url($branch, "/$id/activate"))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($this->url($branch, "/$id/archive"))->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $this->patchJson($this->url($branch, "/$id/deactivate"))->assertRedirect();
        $this->patchJson($this->url($branch, "/$id/deactivate"))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($this->url($branch, "/$id/archive"))->assertRedirect();
        $this->putJson($this->url($branch, "/$id"), $this->input($dentist))->assertStatus(422);
        $this->patchJson($this->url($branch, "/$id/activate"))->assertNotFound();
        $this->patchJson($this->url($branch, "/$id/restore"))->assertRedirect();
        $this->assertSame('inactive', DentistSchedule::findOrFail($id)->status->value);

        $logs = AuditLog::where('entity_type', 'dentist_schedule')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'activated', 'deactivated', 'archived', 'restored'],
            $logs->map(fn ($log) => str_replace('dentist_schedule.', '', $log->action))->all());
        foreach ($logs as $log) {
            $this->assertSame($staff->id, (int) $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertSame(['inactive', 'active'], DB::table('audit_log_changes')->where('audit_log_id', $logs[2]->id)->where('field', 'status')->get(['old_value', 'new_value'])->map(fn ($r) => [$r->old_value, $r->new_value])->first());
    }

    public function test_validation_and_forbidden_fields(): void
    {
        [$staff, $branch] = $this->staff(41);
        $dentist = $this->dentist(41, $branch);
        $schedule = $this->make($branch, $dentist);
        $this->actingAs($staff);
        foreach ([
            ['weekday' => 0], ['weekday' => 8], ['starts_at_local' => '8:00'], ['starts_at_local' => '24:00'], ['ends_at_local' => '08:00'],
            ['starts_at_local' => '13:00'], ['slot_minutes' => 4], ['slot_minutes' => 7], ['slot_minutes' => 125], ['slot_minutes' => 25],
            ['effective_from' => '2026-02-30'], ['effective_from' => 'tomorrow'], ['effective_to' => '2020-01-01'], ['room_id' => 'x'], ['dentist_id' => null],
            ['status' => 'active'], ['clinic_id' => 99], ['branch_id' => 99], ['id' => 99],
        ] as $override) {
            $this->postJson($this->url($branch), $this->input($dentist, $override))->assertUnprocessable();
        }
        $update = ['starts_at_local' => '08:00', 'ends_at_local' => '12:00', 'slot_minutes' => 30, 'effective_from' => $this->day(), 'room_id' => null];
        foreach ([['dentist_id' => $dentist], ['weekday' => 2], ['status' => 'active'], ['branch_id' => 2], ['clinic_id' => 2]] as $extra) {
            $this->putJson($this->url($branch, "/{$schedule->id}"), $update + $extra)->assertUnprocessable();
        }
    }

    public function test_dentist_room_hours_and_overlap_rules(): void
    {
        [$staff, $branch] = $this->staff(41);
        $dentist = $this->dentist(41, $branch);
        $sibling = $this->newBranch(41);
        $loose = $this->dentist(41, null, 'active', 'D-2');
        $elsewhere = $this->dentist(41, $sibling, 'active', 'D-3');
        $suspended = $this->dentist(41, $branch, 'suspended', 'D-4');
        $foreign = $this->dentist(42, $this->newBranch(42), 'active', 'D-5');
        $this->actingAs($staff);
        $post = fn (array $o, ?int $d = null) => $this->postJson($this->url($branch), $this->input($d ?? $dentist, $o));

        foreach ([$loose, $elsewhere, $suspended, $foreign, 99999] as $bad) {
            $post([], $bad)->assertUnprocessable()->assertJsonValidationErrors('dentist_id');
        }
        DB::table('dentist_branch_assignments')->where('dentist_id', $dentist)->update(['status' => 'active', 'ends_on' => $this->day(50)]);
        $post(['effective_to' => null])->assertUnprocessable()->assertJsonValidationErrors('dentist_id');
        $post(['effective_to' => $this->day(60)])->assertUnprocessable()->assertJsonValidationErrors('dentist_id');
        $post(['effective_to' => $this->day(40)])->assertRedirect();
        DB::table('dentist_branch_assignments')->where('dentist_id', $dentist)->update(['ends_on' => null]);

        $own = ClinicRoom::factory()->forBranch(41, $branch->id)->create();
        $other = ClinicRoom::factory()->forBranch(41, $sibling->id)->create();
        $foreignRoom = ClinicRoom::factory()->forBranch(42, (int) DB::table('clinic_branches')->where('clinic_id', 42)->value('id'))->create();
        $idle = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        foreach ([$other, $foreignRoom, $idle] as $room) {
            $post(['room_id' => $room->id])->assertUnprocessable()->assertJsonValidationErrors('room_id');
        }
        $post(['room_id' => 99999])->assertUnprocessable()->assertJsonValidationErrors('room_id');
        $post(['room_id' => $own->id, 'weekday' => 6])->assertRedirect();

        DB::table('branch_working_hours')->insert(['clinic_id' => 41, 'branch_id' => $branch->id, 'weekday' => 0, 'shift_no' => 1, 'opens_at' => '08:00', 'closes_at' => '16:00', 'created_at' => now()]);
        $post(['starts_at_local' => '07:30', 'ends_at_local' => '09:30', 'slot_minutes' => 30])->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post(['starts_at_local' => '15:00', 'ends_at_local' => '17:00', 'slot_minutes' => 30])->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $post([])->assertRedirect();
        $post(['weekday' => 3, 'starts_at_local' => '06:00', 'ends_at_local' => '07:00'])->assertRedirect();

        $first = DentistSchedule::where('weekday', 1)->firstOrFail();
        $this->patchJson($this->url($branch, "/{$first->id}/activate"))->assertRedirect();
        $second = $this->make($branch, $dentist, ['starts_at_local' => '11:00', 'ends_at_local' => '13:00']);
        $this->patchJson($this->url($branch, "/{$second->id}/activate"))->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $touching = $this->make($branch, $dentist, ['starts_at_local' => '12:00', 'ends_at_local' => '14:00']);
        $this->patchJson($this->url($branch, "/{$touching->id}/activate"))->assertRedirect();
        $this->putJson($this->url($branch, "/{$touching->id}"), ['starts_at_local' => '11:00', 'ends_at_local' => '14:00', 'slot_minutes' => 30,
            'effective_from' => $this->day(), 'room_id' => null])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $this->assertSame('12:00', $touching->fresh()->starts_at_local);

        $leaked = $this->postJson($this->url($branch), $this->input($dentist, ['weekday' => 1]))->assertRedirect();
        $siblingSchedule = $this->make($sibling, $dentist, ['weekday' => 5, 'status' => 'active']);
        $this->assertSame('active', $siblingSchedule->fresh()->status->value);
        $mine = $this->make($branch, $dentist, ['weekday' => 5]);
        $response = $this->patchJson($this->url($branch, "/{$mine->id}/activate"))->assertUnprocessable();
        $this->assertStringNotContainsString('08:00', json_encode($response->json('errors')));
    }

    public function test_started_period_keeps_its_start_date_and_closed_branches_refuse_changes(): void
    {
        $this->withoutBranchLifecycleGuard();
        [$staff, $branch] = $this->staff(41);
        $dentist = $this->dentist(41, $branch);
        $started = $this->make($branch, $dentist, ['effective_from' => '2026-02-01']);
        $this->actingAs($staff);
        $body = ['starts_at_local' => '08:00', 'ends_at_local' => '12:00', 'slot_minutes' => 30, 'effective_from' => '2026-01-15', 'room_id' => null];
        $this->putJson($this->url($branch, "/{$started->id}"), $body)->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->putJson($this->url($branch, "/{$started->id}"), ['effective_from' => '2026-02-01', 'effective_to' => '2027-01-01'] + $body)->assertRedirect();
        $this->assertSame('2027-01-01', substr((string) $started->fresh()->effective_to, 0, 10));

        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'closed']);
        $this->postJson($this->url($branch), $this->input($dentist))->assertForbidden();
        $this->patchJson($this->url($branch, "/{$started->id}/activate"))->assertForbidden();
        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'suspended']);
        $this->patchJson($this->url($branch, "/{$started->id}/activate"))->assertForbidden();
        $this->assertSame('inactive', $started->fresh()->status->value);
    }

    public function test_permission_matrix_and_tenant_isolation(): void
    {
        $branch = $this->newBranch(41);
        $dentist = $this->dentist(41, $branch);
        $schedule = $this->make($branch, $dentist);
        $id = $schedule->id;
        $calls = fn () => [
            ['getJson', '', [], Permission::VIEW_DENTIST_SCHEDULES],
            ['postJson', '', $this->input($dentist), Permission::CREATE_DENTIST_SCHEDULES],
            ['putJson', "/$id", ['starts_at_local' => '08:00', 'ends_at_local' => '12:00', 'slot_minutes' => 30, 'effective_from' => $this->day(), 'room_id' => null], Permission::UPDATE_DENTIST_SCHEDULES],
            ['patchJson', "/$id/activate", [], Permission::UPDATE_DENTIST_SCHEDULES],
            ['patchJson', "/$id/deactivate", [], Permission::UPDATE_DENTIST_SCHEDULES],
            ['patchJson', "/$id/archive", [], Permission::ARCHIVE_DENTIST_SCHEDULES],
            ['patchJson', "/$id/restore", [], Permission::RESTORE_DENTIST_SCHEDULES],
        ];

        $this->getJson($this->url($branch))->assertUnauthorized();
        foreach ([[], [Permission::CREATE_DENTIST_SCHEDULES, Permission::UPDATE_DENTIST_SCHEDULES, Permission::ARCHIVE_DENTIST_SCHEDULES, Permission::RESTORE_DENTIST_SCHEDULES]] as $set) {
            [$user] = $this->staff(41, $set, $branch);
            foreach ($calls() as [$method, $suffix, $body]) {
                $this->actingAs($user)->{$method}($this->url($branch, $suffix), $body)->assertForbidden();
            }
        }
        foreach ([Permission::CREATE_DENTIST_SCHEDULES, Permission::UPDATE_DENTIST_SCHEDULES, Permission::ARCHIVE_DENTIST_SCHEDULES, Permission::RESTORE_DENTIST_SCHEDULES] as $only) {
            [$user] = $this->staff(41, [Permission::VIEW_DENTIST_SCHEDULES, $only], $branch);
            foreach ($calls() as [$method, $suffix, $body, $needs]) {
                $status = $this->actingAs($user)->{$method}($this->url($branch, $suffix), $body)->getStatusCode();
                if ($needs === $only || $needs === Permission::VIEW_DENTIST_SCHEDULES) {
                    $this->assertNotSame(403, $status, "$method $suffix with $only");
                } else {
                    $this->assertSame(403, $status, "$method $suffix with $only");
                }
            }
        }

        [$viewer] = $this->staff(41, [Permission::VIEW_DENTIST_SCHEDULES], $branch);
        $this->actingAs($viewer)->getJson($this->url($branch, '/options'))->assertForbidden();

        [$sameClinic, $otherBranch] = $this->staff(41);
        $this->actingAs($sameClinic)->getJson($this->url($branch))->assertForbidden();
        $this->patchJson($this->url($otherBranch, "/$id/deactivate"))->assertNotFound();
        $this->getJson($this->url($otherBranch))->assertOk()->assertJsonCount(0, 'data');

        [$stranger] = $this->staff(42);
        $this->actingAs($stranger)->getJson($this->url($branch))->assertForbidden();
        $this->patchJson($this->url($branch, "/$id/activate"))->assertForbidden();
        $this->assertSame('inactive', $schedule->fresh()->status->value);
    }

    public function test_listing_search_filters_sort_paging_and_options(): void
    {
        [$staff, $branch] = $this->staff(41);
        $a = $this->dentist(41, $branch, 'active', 'D-1');
        $b = $this->dentist(41, $branch, 'active', 'D-2');
        DB::table('employees')->where('employee_no', 'D-2')->update(['last_name' => 'Zafari']);
        $this->make($branch, $a, ['weekday' => 2, 'status' => 'active']);
        $this->make($branch, $a, ['weekday' => 1]);
        $this->make($branch, $b, ['weekday' => 3, 'starts_at_local' => '09:00', 'ends_at_local' => '11:00']);
        $archived = $this->make($branch, $b, ['weekday' => 4]);
        $archived->delete();
        $otherBranch = $this->newBranch(41);
        $this->make($otherBranch, $this->dentist(41, $otherBranch, 'active', 'D-9'));
        $this->actingAs($staff);
        $get = fn (string $q = '') => $this->getJson($this->url($branch).$q)->assertOk();

        $this->assertSame(3, $get()->json('total'));
        $this->assertSame([1, 2, 3], array_column($get()->json('data'), 'weekday'));
        $this->assertSame([3, 2, 1], array_column($get('?dir=desc')->json('data'), 'weekday'));
        $this->assertSame(1, $get('?status=archived')->json('total'));
        $this->assertSame(1, $get('?status=active')->json('total'));
        $this->assertSame(2, $get('?status=inactive')->json('total'));
        $this->assertSame(3, $get('?q=Zahra')->json('total'));
        $this->assertSame(1, $get('?q=Zafari')->json('total'));
        $this->assertSame(1, $get('?q=REG-D-2')->json('total'));
        $this->assertSame(0, $get('?q=%25')->json('total'));
        $this->assertSame(1, $get('?weekday=3')->json('total'));
        $this->assertSame(2, $get("?dentist_id=$a")->json('total'));
        $this->assertSame('Zafari', $get('?sort=dentist&dir=desc')->json('data.0.dentist_last_name'));
        $this->assertSame(3, count($get('?per_page=10&page=1')->json('data')));
        $this->assertSame([], $get('?per_page=10&page=2')->json('data'));
        $this->getJson($this->url($branch).'?per_page=7')->assertUnprocessable();
        $this->getJson($this->url($branch).'?sort=password')->assertUnprocessable();

        $options = $this->getJson($this->url($branch, '/options'))->assertOk()->json();
        $this->assertSame([$a, $b], array_column($options['dentists'], 'id'));
        $this->assertSame([], $options['rooms']);
    }

    public function test_page_props_filters_abilities_options_and_sidebar_flag(): void
    {
        $this->withoutVite();
        [$viewer, $branch] = $this->staff(41, [Permission::VIEW_DENTIST_SCHEDULES]);
        [$manager] = $this->staff(41, null, $branch);
        $dentist = $this->dentist(41, $branch);
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['code' => 'RM-1']);
        $this->make($branch, $dentist, ['room_id' => $room->id, 'weekday' => 6]);
        $url = $this->url($branch);

        $this->actingAs($viewer)->get($url.'?status=inactive&weekday=6')->assertInertia(fn (Assert $page) => $page
            ->component('clinic/dentist-schedules/index')
            ->where('schedules.total', 1)->where('schedules.data.0.room_code', 'RM-1')
            ->where('schedules.data.0.dentist_last_name', 'Ahmadi')
            ->where('filters.weekday', '6')->where('base', $url)
            ->where('options', ['dentists' => [], 'rooms' => []])
            ->where('abilities', ['create' => false, 'update' => false, 'archive' => false, 'restore' => false])
            ->where('can.dentistSchedulesView', true));
        $this->actingAs($manager)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['create' => true, 'update' => true, 'archive' => true, 'restore' => true])
            ->where('options.dentists.0.id', $dentist)->where('options.rooms.0.code', 'RM-1'));
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.room_code', 'RM-1');

        [$nobody] = $this->staff(41, [Permission::CREATE_DENTIST_SCHEDULES]);
        $this->actingAs($nobody)->get($url)->assertForbidden();
    }

    public function test_failed_audit_rolls_back_every_write(): void
    {
        [$staff, $branch] = $this->staff(41);
        $dentist = $this->dentist(41, $branch);
        $schedule = $this->make($branch, $dentist);
        DB::unprepared("CREATE TRIGGER fail_schedule_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action LIKE 'dentist_schedule.%' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->actingAs($staff)->withoutExceptionHandling();

        foreach ([
            fn () => $this->postJson($this->url($branch), $this->input($dentist)),
            fn () => $this->patchJson($this->url($branch, "/{$schedule->id}/activate")),
            fn () => $this->putJson($this->url($branch, "/{$schedule->id}"), ['starts_at_local' => '09:00', 'ends_at_local' => '11:00', 'slot_minutes' => 30, 'effective_from' => $this->day(), 'room_id' => null]),
            fn () => $this->patchJson($this->url($branch, "/{$schedule->id}/archive")),
        ] as $write) {
            try {
                $write();
                $this->fail('Expected audit failure.');
            } catch (\Throwable $error) {
                $this->assertStringContainsString('fixture audit failure', $error->getMessage());
            }
        }
        $fresh = DentistSchedule::withTrashed()->get();
        $this->assertCount(1, $fresh);
        $this->assertSame('inactive', $fresh[0]->status->value);
        $this->assertSame('08:00', $fresh[0]->starts_at_local);
        $this->assertNull($fresh[0]->deleted_at);
    }
}

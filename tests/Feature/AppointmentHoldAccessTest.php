<?php

namespace Tests\Feature;

use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentHold;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\DentistSchedules\DentistSchedule;
use App\Models\Permissions\Permission;
use App\Services\Appointments\AppointmentHoldService;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BuildsAppointmentBranch;
use Tests\TestCase;

final class AppointmentHoldAccessTest extends TestCase
{
    use BuildsAppointmentBranch, RefreshDatabase;

    private const ALL = [
        Permission::VIEW_APPOINTMENT_HOLDS, Permission::CREATE_APPOINTMENT_HOLDS, Permission::UPDATE_APPOINTMENT_HOLDS,
        Permission::VIEW_APPOINTMENTS, Permission::CREATE_APPOINTMENTS, Permission::UPDATE_APPOINTMENTS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function holds(ClinicBranch $branch): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/appointment-holds";
    }

    private function slot(int $patient, int $dentist, string $time = '08:00'): array
    {
        return ['patient_id' => $patient, 'dentist_id' => $dentist,
            'starts_at_local' => $this->monday().'T'.$time, 'duration_minutes' => 30];
    }

    private function keepSessionCookie(): void
    {
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }

    public function test_time_off_between_hold_and_conversion_keeps_the_hold(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $url = $this->holds($branch);
        $this->actingAs($user)->postJson($url, $this->slot($patient, $dentist))->assertStatus(303);
        $this->keepSessionCookie();
        $hold = AppointmentHold::sole();
        DB::table('dentist_time_off')->insert([
            'clinic_id' => 41, 'branch_id' => $branch->id, 'dentist_id' => $dentist, 'created_by' => $user->id,
            'approved_by' => $user->id, 'approval_status' => 'approved',
            'starts_at' => $this->monday().' 08:15:00', 'ends_at' => $this->monday().' 09:00:00',
        ]);
        $this->postJson($url, $this->slot($patient, $dentist, '08:30'))->assertJsonValidationErrors('starts_at_local');
        $this->patchJson("$url/$hold->id/convert", ['clinic_service_id' => $service])->assertJsonValidationErrors('starts_at_local');
        $this->assertSame('held', AppointmentHold::sole()->getRawOriginal('status'));
        $this->assertSame(0, Appointment::count());
    }

    public function test_a_closure_blocks_new_holds_and_rolls_back_conversion_of_an_existing_hold(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $url = $this->holds($branch);
        $this->actingAs($user)->postJson($url, $this->slot($patient, $dentist))->assertStatus(303);
        $this->keepSessionCookie();
        $hold = AppointmentHold::sole();
        DB::table('branch_closures')->insert([
            'clinic_id' => 41, 'branch_id' => $branch->id, 'created_by' => $user->id, 'reason' => 'Maintenance',
            'starts_at' => $this->monday().' 08:15:00', 'ends_at' => $this->monday().' 09:00:00',
        ]);
        $this->postJson($url, $this->slot($patient, $dentist, '08:30'))->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $this->patchJson("$url/$hold->id/convert", ['clinic_service_id' => $service])->assertUnprocessable()->assertJsonValidationErrors('starts_at_local');
        $this->assertSame('held', AppointmentHold::sole()->getRawOriginal('status'));
        $this->assertSame(0, Appointment::count());
    }

    public function test_browser_page_scopes_options_and_navigation_and_handles_revoked_access(): void
    {
        [$user, $branch, $patient, $dentist] = $this->world();
        $url = $this->holds($branch);
        $this->actingAs($user)->postJson($url, $this->slot($patient, $dentist))->assertStatus(303);
        $this->keepSessionCookie();
        $digest = AppointmentHold::sole()->getRawOriginal('hold_token_hash');
        $this->get($url)->assertOk()->assertDontSee($digest)->assertInertia(fn (Assert $page) => $page
            ->component('clinic/appointment-holds/index')
            ->where('appointmentHoldsUrl', $url)->where('base', $url)
            ->where('branch.id', $branch->id)->where('time_zone', 'UTC')
            ->where('holds.data.0.can_convert', true)->missing('holds.data.0.hold_token_hash')
            ->has('options.patients', 1)->has('options.dentists', 1)->has('options.services', 1));

        [$reader] = $this->staff(41, [Permission::VIEW_APPOINTMENT_HOLDS], $branch);
        $this->actingAs($reader)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('abilities.update', false)->where('abilities.create', false)
            ->where('holds.data.0.can_convert', false)->where('options.patients', [])->where('options.services', []));
        [$denied] = $this->staff(41, [], $branch);
        $this->actingAs($denied)->get($url)->assertForbidden()->assertInertia(fn (Assert $page) => $page
            ->component('errors/forbidden')->where('appointmentHoldsUrl', null)->missing('holds'));
    }

    public function test_dari_and_pashto_use_rtl_and_localized_validation(): void
    {
        [$user, $branch] = $this->world();
        $this->actingAs($user);
        $url = $this->holds($branch);
        foreach (['fa-AF', 'ps-AF'] as $locale) {
            $messages = json_decode(file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
            $this->withSession(['locale' => $locale])->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('locale', $locale)->where('direction', 'rtl')
                ->where('translations.Appointment holds', $messages['Appointment holds']));
            $this->withSession(['locale' => $locale])->postJson($url, ['hold_minutes' => 2])
                ->assertUnprocessable()->assertJsonPath('errors.hold_minutes.0', $messages['Enter a hold of 5 to 1440 minutes.']);
        }
    }

    public function test_create_search_and_atomic_conversion_records_a_confirmed_booking_and_redacted_audits(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $url = $this->holds($branch);
        $room = $this->room(41, $branch);
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('holds.total', 0);
        $this->getJson("$url/options?q=PT-000001")->assertOk()->assertJsonPath('patients.0.id', $patient);
        $this->postJson($url, $this->slot($patient, $dentist) + ['room_id' => $room])->assertStatus(303);
        $this->keepSessionCookie();
        $hold = AppointmentHold::sole();
        $this->assertSame('held', $hold->status->value);
        $this->assertEqualsWithDelta(1800, now()->diffInSeconds($hold->expires_at), 5);
        $page = $this->getJson("$url?q=Patient&status=held&sort=expires_at&dir=desc&per_page=10&date=".$this->monday())
            ->assertOk()->assertJsonPath('holds.data.0.id', $hold->id)->assertJsonPath('holds.data.0.can_convert', true)
            ->assertJsonMissingPath('holds.data.0.hold_token_hash');
        $this->getJson("$url?q=%25")->assertJsonPath('holds.total', 0);
        $this->patchJson("$url/$hold->id/expire")->assertUnprocessable();
        $this->patchJson("$url/$hold->id/convert", ['clinic_service_id' => $service])->assertStatus(303);
        $appointment = Appointment::sole();
        $this->assertSame('confirmed', $appointment->status->value);
        $this->assertSame('converted', $hold->fresh()->status->value);
        $this->assertSame($room, $appointment->room_id);
        $this->assertSame($patient, $appointment->patient_id);
        $this->assertSame($dentist, $appointment->dentist_id);
        $this->assertTrue($appointment->starts_at->eq($hold->starts_at));
        $this->assertTrue($appointment->ends_at->eq($hold->ends_at));
        $this->assertDatabaseHas('appointment_events', ['appointment_id' => $appointment->id, 'new_status' => 'confirmed']);
        $this->patchJson("$url/$hold->id/convert", ['clinic_service_id' => $service])->assertUnprocessable();
        $this->patchJson("$url/$hold->id/release")->assertUnprocessable();
        $this->patchJson("$url/$hold->id/archive")->assertUnprocessable();
        $this->assertDatabaseCount('appointments', 1);
        $logs = AuditLog::where('entity_type', 'appointment_hold')->get();
        $this->assertEqualsCanonicalizing(['appointment_hold.held', 'appointment_hold.converted'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($user->id, $log->actor_id);
        }
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $logs->firstWhere('action', 'appointment_hold.converted')->id,
            'field' => 'appointment_id', 'new_value' => (string) $appointment->id]);
        $visible = $page->getContent().$logs->toJson().DB::table('audit_log_changes')->get()->toJson();
        $this->assertStringNotContainsString($hold->hold_token_hash, $visible);
        $this->assertStringNotContainsString('hold_token', $visible);
    }

    public function test_branch_and_tenant_isolation_and_default_deny_apply_even_to_direct_service_calls(): void
    {
        [$user, $branch, $patient, $dentist] = $this->world();
        [$foreign, $away] = $this->staff(42);
        $otherPatient = $this->patient(42, $away);
        $otherDentist = $this->dentist(42, $away, no: 'D-42');
        $otherService = $this->service(42);
        [$otherStaff, $sibling] = $this->staff(41);
        [$viewer] = $this->staff(41, [Permission::VIEW_APPOINTMENT_HOLDS], $branch);
        [$blind] = $this->staff(41, [Permission::CREATE_APPOINTMENT_HOLDS, Permission::UPDATE_APPOINTMENT_HOLDS], $branch);
        $slot = $this->slot($patient, $dentist);
        $url = $this->holds($branch);
        $this->getJson($url)->assertUnauthorized();
        foreach ([$foreign, $otherStaff, $blind] as $actor) {
            $this->actingAs($actor)->getJson($url)->assertForbidden();
            $this->postJson($url, $slot)->assertForbidden();
        }
        $this->actingAs($viewer)->getJson($url)->assertOk();
        $this->getJson("$url/options")->assertForbidden();
        $this->postJson($url, $slot)->assertForbidden();
        $this->actingAs($user)->getJson(str_replace('clinics/41', 'clinics/42', $url))->assertNotFound();
        foreach (['dentist_id' => $otherDentist, 'patient_id' => $otherPatient, 'room_id' => $this->room(42, $away)] as $key => $value) {
            $this->postJson($url, [$key => $value] + $slot)->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->postJson($url, ['room_id' => $this->room(41, $sibling)] + $slot)->assertUnprocessable()->assertJsonValidationErrors('room_id');
        $this->postJson($url, $slot)->assertStatus(303);
        $this->keepSessionCookie();
        $id = AppointmentHold::sole()->id;
        $this->patchJson("$url/$id/convert", ['clinic_service_id' => $otherService])->assertUnprocessable()->assertJsonValidationErrors('clinic_service_id');
        $this->actingAs($viewer)->patchJson("$url/$id/release")->assertForbidden();
        foreach ([[$foreign, $away], [$otherStaff, $sibling]] as [$actor, $own]) {
            $this->actingAs($actor)->getJson($this->holds($own))->assertJsonPath('holds.total', 0);
            $this->getJson("$url/options")->assertForbidden();
            foreach (['release', 'expire', 'convert', 'archive', 'restore'] as $action) {
                $payload = $action === 'convert' ? ['clinic_service_id' => $otherService] : [];
                $this->patchJson("$url/$id/$action", $payload)->assertForbidden();
                $this->patchJson($this->holds($own)."/$id/$action", $payload)->assertNotFound();
            }
        }
        $this->assertDatabaseHas('appointment_holds', ['id' => $id, 'status' => 'held']);
        $this->assertDatabaseCount('appointments', 0);
        $this->assertSame(['appointment_hold.held'], AuditLog::where('entity_type', 'appointment_hold')->pluck('action')->all());
        $this->expectException(HttpException::class);
        app(AppointmentHoldService::class)->release($foreign, $branch, $id);
    }

    public function test_invalid_payloads_and_slot_conflicts_are_rejected_on_either_booking_path(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $url = $this->holds($branch);
        $slot = $this->slot($patient, $dentist);
        $this->actingAs($user);
        foreach (['hold_minutes' => 4, 'duration_minutes' => 0, 'starts_at_local' => 'invalid',
            'hold_token_hash' => 'forged', 'status' => 'converted', 'clinic_id' => 42, 'hold_minutes_tampered' => 5] as $key => $value) {
            $this->postJson($url, [$key => $value] + $slot)->assertUnprocessable();
        }
        $this->postJson($url, $this->slot($patient, $dentist, '08:15'))->assertUnprocessable();
        $this->postJson($url, $this->slot($patient, $dentist, '12:00'))->assertUnprocessable();
        $this->postJson($url, $slot)->assertStatus(303);
        $this->postJson($url, $slot)->assertUnprocessable();
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service))->assertUnprocessable();
        $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '08:30'))->assertRedirect();
        $appointment = Appointment::sole();
        $this->putJson($this->url($branch, "/$appointment->id"), $this->edit($patient, $dentist, $service))->assertUnprocessable();
        $this->postJson($url, $this->slot($patient, $dentist, '08:30'))->assertUnprocessable();
        $this->assertDatabaseCount('appointment_holds', 1);
    }

    public function test_a_dentist_buffer_crosses_branches_without_disclosing_the_other_booking(): void
    {
        [$user, $branch, $patient, $dentist] = $this->world();
        [$other, $sibling] = $this->staff(41);
        $secondPatient = $this->patient(41, $sibling, 'PT-000002');
        DB::table('dentist_branch_assignments')->insert(['clinic_id' => 41, 'branch_id' => $sibling->id, 'dentist_id' => $dentist,
            'starts_on' => '2026-01-01', 'status' => 'active']);
        DentistSchedule::factory()->forDentist(41, $sibling->id, $dentist)->active()
            ->create(['starts_at_local' => '12:00', 'ends_at_local' => '15:00']);
        DB::table('branch_settings')->insert(['clinic_id' => 41, 'branch_id' => $sibling->id, 'booking_buffer_minutes' => 30]);
        $this->actingAs($user)->postJson($this->holds($branch), $this->slot($patient, $dentist, '11:30'))->assertStatus(303);
        $url = $this->holds($sibling);
        $this->actingAs($other)->getJson($url)->assertJsonPath('holds.total', 0);
        $this->postJson($url, $this->slot($secondPatient, $dentist, '12:00'))->assertUnprocessable()
            ->assertJsonValidationErrors('starts_at_local')->assertDontSee('PT-000001');
        $this->postJson($url, $this->slot($secondPatient, $dentist, '12:30'))->assertStatus(303);
    }

    public function test_release_archive_and_restore_preserve_history_and_recheck_conflicts(): void
    {
        [$user, $branch, $patient, $dentist] = $this->world();
        $url = $this->holds($branch);
        $slot = $this->slot($patient, $dentist);
        $this->actingAs($user)->postJson($url, $slot)->assertStatus(303);
        $id = AppointmentHold::sole()->id;
        $this->patchJson("$url/$id/archive")->assertUnprocessable();
        $this->patchJson("$url/$id/release", ['patient_id' => 1])->assertUnprocessable();
        $this->patchJson("$url/$id/release")->assertStatus(303);
        $this->patchJson("$url/$id/release")->assertUnprocessable();
        config(['appointment_holds.held_ids.41' => [$id]]);
        $this->patchJson("$url/$id/archive")->assertUnprocessable();
        config(['appointment_holds.held_ids.41' => [], 'appointment_holds.protected_codes.41' => ['released']]);
        $this->patchJson("$url/$id/archive")->assertUnprocessable();
        config(['appointment_holds.protected_codes.41' => []]);
        $this->patchJson("$url/$id/archive")->assertStatus(303);
        $this->getJson("$url?status=archived")->assertJsonPath('holds.data.0.archived', true);
        $this->postJson($url, $slot)->assertStatus(303);
        $this->patchJson("$url/$id/restore")->assertUnprocessable();
        $other = AppointmentHold::sole();
        $this->patchJson("$url/$other->id/release")->assertStatus(303);
        $this->patchJson("$url/$id/restore")->assertStatus(303);
        $this->assertSame('released', AppointmentHold::findOrFail($id)->status->value);
        foreach (['released', 'archived', 'restored'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['entity_type' => 'appointment_hold', 'entity_id' => (string) $id, 'action' => 'appointment_hold.'.$action]);
        }
    }

    public function test_conversion_needs_the_creating_user_session_and_appointment_permissions(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        [$other] = $this->staff(41, self::ALL, $branch);
        [$limited] = $this->staff(41, [Permission::VIEW_APPOINTMENT_HOLDS, Permission::CREATE_APPOINTMENT_HOLDS, Permission::UPDATE_APPOINTMENT_HOLDS], $branch);
        $url = $this->holds($branch);
        $this->actingAs($user)->postJson($url, $this->slot($patient, $dentist))->assertStatus(303);
        $this->keepSessionCookie();
        $id = AppointmentHold::sole()->id;
        $data = ['clinic_service_id' => $service];
        $this->actingAs($other)->patchJson("$url/$id/convert", $data)->assertForbidden();
        $this->getJson($url)->assertJsonPath('holds.data.0.can_convert', false);
        $this->actingAs($user)->withCookie(config('session.cookie'), bin2hex(random_bytes(20)));
        $this->patchJson("$url/$id/convert", $data)->assertForbidden();
        $this->actingAs($limited)->postJson($url, $this->slot($patient, $dentist, '09:00'))->assertStatus(303);
        $last = AppointmentHold::max('id');
        $this->patchJson("$url/$last/convert", $data)->assertForbidden();
        $this->assertDatabaseCount('appointments', 0);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_expiry_is_audited_on_explicit_action_stale_conversion_and_rebooking(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $url = $this->holds($branch);
        $this->actingAs($user);
        foreach (['08:00', '09:00', '10:00'] as $time) {
            $this->postJson($url, $this->slot($patient, $dentist, $time))->assertStatus(303);
            $this->keepSessionCookie();
        }
        [$first, $second, $third] = AppointmentHold::orderBy('id')->pluck('id')->all();
        $clock = now('UTC')->addHour();
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('current_timestamp', fn () => $clock->toDateTimeString(), 0);
        try {
            $this->getJson($url)->assertJsonPath('holds.data.0.due', true);
            $this->patchJson("$url/$first/expire")->assertStatus(303);
            $this->patchJson("$url/$first/expire")->assertUnprocessable();
            $this->patchJson("$url/$second/convert", ['clinic_service_id' => $service])
                ->assertUnprocessable()->assertJsonValidationErrors('status');
            $this->assertDatabaseCount('appointments', 0);
            $this->postJson($this->url($branch), $this->input($patient, $dentist, $service, '10:00'))->assertRedirect();
            foreach ([$first, $second, $third] as $id) {
                $this->assertDatabaseHas('appointment_holds', ['id' => $id, 'status' => 'expired']);
                $this->assertDatabaseHas('audit_logs', ['action' => 'appointment_hold.expired', 'entity_id' => (string) $id]);
            }
            $this->assertDatabaseCount('appointments', 1);
        } finally {
            $pdo->sqliteCreateFunction('current_timestamp', fn () => gmdate('Y-m-d H:i:s'), 0);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_expired_hold_cannot_claim_a_slot_reserved_for_another_patient(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $replacement = $this->patient(41, $branch, 'PT-000002');
        $url = $this->holds($branch);
        $this->actingAs($user)->postJson($url, $this->slot($patient, $dentist) + ['hold_minutes' => 5])->assertStatus(303);
        $this->keepSessionCookie();
        $old = AppointmentHold::sole();
        $boundary = $old->expires_at->toDateTimeString();
        DB::connection()->getPdo()->sqliteCreateFunction('current_timestamp', fn () => $boundary, 0);

        $this->postJson($url, $this->slot($replacement, $dentist))->assertStatus(303);
        $this->assertSame('expired', $old->fresh()->status->value);
        $new = AppointmentHold::where('status', 'held')->sole();
        $payload = ['clinic_service_id' => $service];
        $this->patchJson("$url/$old->id/convert", $payload)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertDatabaseCount('appointments', 0);
        $this->patchJson("$url/$new->id/convert", $payload)->assertStatus(303);
        $this->postJson($url, $this->slot($patient, $dentist))->assertUnprocessable();
        $this->assertSame($replacement, Appointment::sole()->patient_id);
        $this->assertSame(['appointment_hold.held', 'appointment_hold.expired', 'appointment_hold.held', 'appointment_hold.converted'],
            AuditLog::where('entity_type', 'appointment_hold')->orderBy('id')->pluck('action')->all());
    }

    public function test_audit_failure_rolls_back_status_booking_and_event(): void
    {
        [$user, $branch, $patient, $dentist, $service] = $this->world();
        $url = $this->holds($branch);
        $this->actingAs($user)->postJson($url, $this->slot($patient, $dentist))->assertStatus(303);
        $this->keepSessionCookie();
        $id = AppointmentHold::sole()->id;
        DB::unprepared("CREATE TRIGGER reject_conversion_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'appointment_hold.converted' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        $this->patchJson("$url/$id/convert", ['clinic_service_id' => $service])->assertStatus(500);
        $this->assertDatabaseHas('appointment_holds', ['id' => $id, 'status' => 'held']);
        $this->assertDatabaseCount('appointment_events', 0);
        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('appointment_number_sequences', 0);
        DB::unprepared('DROP TRIGGER reject_conversion_audit');
        $this->patchJson("$url/$id/convert", ['clinic_service_id' => $service])->assertStatus(303);
    }
}

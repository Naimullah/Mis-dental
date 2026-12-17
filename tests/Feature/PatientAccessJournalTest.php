<?php

namespace Tests\Feature;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientAccessJournal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class PatientAccessJournalTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_every_decision_is_stored_with_a_verifiable_signed_record(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $this->actingAs($actor);

        foreach (PatientAccessAction::cases() as $action) {
            foreach (PatientAccessResult::cases() as $result) {
                $event = $this->journal()->record(50, $branch->id, $patient->id, $action, $result);
                $this->assertNotNull($event);
                $event = $event->fresh();
                $this->assertSame([50, $branch->id, $patient->id, $actor->id], [$event->clinic_id, $event->branch_id, $event->patient_id, $event->user_id]);
                $this->assertSame([$action, $result, $action->purpose()], [$event->action, $event->result, $event->purpose]);

                $log = AuditLog::query()->where('entity_type', 'patient_access_event')->where('entity_id', (string) $event->id)->sole();
                $this->assertTrue(app(AuditTrail::class)->verify($log));
                $this->assertSame(
                    ['patient_access_event.recorded', 50, $actor->id, $result === PatientAccessResult::Allowed ? 'success' : 'failure'],
                    [$log->action, (int) $log->clinic_id, (int) $log->actor_id, $log->result],
                );
                $changes = DB::table('audit_log_changes')->where('audit_log_id', $log->id)->orderBy('field')->get();
                foreach ($changes as $change) {
                    $this->assertTrue(app(AuditTrail::class)->verifyChange([
                        'audit_log_id' => $change->audit_log_id,
                        'field' => $change->field,
                        'old_value' => $change->old_value,
                        'new_value' => $change->new_value,
                        'integrity_hash' => $change->integrity_hash,
                    ]));
                }
                $this->assertSame([
                    'action' => $action->value,
                    'branch_id' => (string) $branch->id,
                    'occurred_at' => $event->getRawOriginal('occurred_at'),
                    'patient_id' => (string) $patient->id,
                    'purpose' => $action->purpose()->value,
                    'result' => $result->value,
                    'user_id' => (string) $actor->id,
                ], $changes->pluck('new_value', 'field')->all());
            }
        }
        $this->assertDatabaseCount('patient_access_events', 6);
    }

    public function test_one_decision_is_recorded_once_per_request_and_again_in_the_next(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $this->actingAs($actor);
        $view = fn () => $this->journal()->record(50, $branch->id, $patient->id, PatientAccessAction::PatientViewed, PatientAccessResult::Allowed);

        $first = $view();
        $this->assertSame($first->id, $view()->id);
        $this->assertDatabaseCount('patient_access_events', 1);

        $this->app->instance('request', new Request);
        $this->assertNotSame($first->id, $view()->id);
        $this->assertDatabaseCount('patient_access_events', 2);
    }

    public function test_a_rolled_back_event_is_recorded_again_on_retry(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $this->actingAs($actor);
        $view = fn () => $this->journal()->record(50, $branch->id, $patient->id, PatientAccessAction::PatientViewed, PatientAccessResult::Allowed);

        try {
            DB::transaction(function () use ($view): void {
                $view();
                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException) {
        }
        $this->assertDatabaseCount('patient_access_events', 0);

        $view();
        $this->assertDatabaseCount('patient_access_events', 1);
        $this->assertSame(1, AuditLog::query()->where('entity_type', 'patient_access_event')->count());
    }

    public function test_a_failed_signature_leaves_no_event_and_never_allows(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $this->actingAs($actor);
        DB::unprepared("CREATE TRIGGER test_refuse_signature BEFORE INSERT ON audit_log_changes BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $record = fn (PatientAccessResult $result) => $this->journal()
            ->record(50, $branch->id, $patient->id, PatientAccessAction::PatientViewed, $result);

        $this->assertThrows(fn () => $record(PatientAccessResult::Allowed), Throwable::class);
        Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context): bool => array_keys($context) === ['clinic_id', 'action', 'exception']);
        $this->assertNull($record(PatientAccessResult::Denied));

        $this->assertDatabaseCount('patient_access_events', 0);
        $this->assertSame(0, AuditLog::query()->where('entity_type', 'patient_access_event')->count());
    }

    public function test_references_outside_the_signed_in_clinic_are_never_stored(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        [$foreignPatient, $foreignBranch, $foreignActor] = $this->context(51);

        $cases = [
            'signed out' => [null, 50, $branch->id, $patient->id],
            'platform account' => [User::factory()->create(), 50, $branch->id, $patient->id],
            'account of another clinic' => [$foreignActor, 50, $branch->id, $patient->id],
            'another clinic' => [$actor, 51, $foreignBranch->id, $foreignPatient->id],
            'foreign branch' => [$actor, 50, $foreignBranch->id, $patient->id],
            'foreign patient' => [$actor, 50, $branch->id, $foreignPatient->id],
            'unknown patient' => [$actor, 50, $branch->id, 999999],
        ];
        foreach ($cases as $case => [$user, $clinicId, $branchId, $patientId]) {
            $user === null ? auth()->logout() : $this->actingAs($user);
            $record = fn (PatientAccessResult $result) => $this->journal()
                ->record($clinicId, $branchId, $patientId, PatientAccessAction::PatientViewed, $result);

            $this->assertNull($record(PatientAccessResult::Denied), $case);
            $this->assertThrows(fn () => $record(PatientAccessResult::Allowed), RuntimeException::class);
        }
        $this->assertDatabaseCount('patient_access_events', 0);
    }

    public function test_a_user_without_the_branch_cannot_be_recorded_as_allowed(): void
    {
        [$patient, $branch] = $this->context(50);
        [, $otherBranch, $elsewhere] = $this->context(50, 'PT-000002', 'OTHER');
        $this->actingAs($elsewhere);
        $record = fn (PatientAccessResult $result) => $this->journal()
            ->record(50, $branch->id, $patient->id, PatientAccessAction::PatientViewed, $result);

        $this->assertThrows(fn () => $record(PatientAccessResult::Allowed), RuntimeException::class);
        $this->assertDatabaseCount('patient_access_events', 0);
        $this->assertSame(PatientAccessResult::Denied, $record(PatientAccessResult::Denied)?->result);
        $this->assertNotSame($branch->id, $otherBranch->id);
    }

    public function test_a_revoked_member_can_still_have_a_refusal_recorded(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        DB::table('user_branch_memberships')->where('user_id', $actor->id)->update(['status' => 'revoked']);
        $this->actingAs($actor);
        $record = fn (PatientAccessResult $result) => $this->journal()
            ->record(50, $branch->id, $patient->id, PatientAccessAction::PatientViewed, $result);

        $this->assertThrows(fn () => $record(PatientAccessResult::Allowed), RuntimeException::class);
        $this->assertSame(PatientAccessResult::Denied, $record(PatientAccessResult::Denied)?->result);
        $this->assertDatabaseCount('patient_access_events', 1);
    }

    public function test_no_route_exposes_the_journal(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertDoesNotMatchRegularExpression('/access[-_.]events?/i', $route->uri().' '.$route->getName());
        }
    }

    private function journal(): PatientAccessJournal
    {
        return app(PatientAccessJournal::class);
    }

    /** @return array{Patient, ClinicBranch, User} */
    private function context(int $clinicId, string $number = 'PT-000001', string $code = 'PAE'): array
    {
        $this->ensureClinic($clinicId);
        $branch = ClinicBranch::query()->findOrFail(DB::table('clinic_branches')
            ->insertGetId(['clinic_id' => $clinicId, 'code' => $code, 'name' => 'Fixture branch']));
        $actor = User::factory()->create(['scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert([
            'clinic_id' => $clinicId, 'branch_id' => $branch->id, 'user_id' => $actor->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $patient = Patient::factory()->registeredAt($branch, $actor, $number)->create();

        return [$patient, $branch, $actor];
    }
}

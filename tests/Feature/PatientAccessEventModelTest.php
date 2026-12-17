<?php

namespace Tests\Feature;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessPurpose;
use App\Enums\PatientAccessResult;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientAccessEvent;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class PatientAccessEventModelTest extends TestCase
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

    public function test_casts_and_relationships_match_the_approved_table(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $event = PatientAccessEvent::factory()->forContext($patient, $branch, $actor)->create()->refresh();

        $this->assertSame('patient_access_events', $event->getTable());
        $this->assertFalse($event->usesTimestamps());
        foreach (['id', 'clinic_id', 'branch_id', 'patient_id', 'user_id'] as $column) {
            $this->assertSame('integer', $event->getCasts()[$column]);
        }
        $this->assertSame(PatientAccessAction::PatientViewed, $event->action);
        $this->assertSame(PatientAccessResult::Allowed, $event->result);
        $this->assertSame(PatientAccessPurpose::PatientRecordView, $event->purpose);
        $this->assertInstanceOf(CarbonImmutable::class, $event->occurred_at);
        $this->assertSame(0, $event->occurred_at->getOffset());
        $this->assertSame($event->occurred_at->format('Y-m-d H:i:s'), $event->getRawOriginal('occurred_at'));
        $this->assertSame(50, $event->clinic->id);
        $this->assertTrue($event->branch->is($branch));
        $this->assertTrue($event->patient->is($patient));
        $this->assertTrue($event->actor->is($actor));

        $probe = new PatientAccessEvent;
        $probe->forceFill(['occurred_at' => '2026-12-12T12:30:00+04:30']);
        $this->assertSame('2026-12-12 08:00:00', $probe->getAttributes()['occurred_at']);
    }

    public function test_every_enum_value_and_pair_is_accepted_by_the_database(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $factory = PatientAccessEvent::factory()->forContext($patient, $branch, $actor);
        foreach (PatientAccessAction::cases() as $action) {
            $allowed = $factory->action($action)->create()->refresh();
            $denied = $factory->action($action)->denied()->create()->refresh();
            $this->assertSame($action->purpose(), $allowed->purpose);
            $this->assertSame(PatientAccessResult::Denied, $denied->result);
        }

        $this->assertSame(array_column(PatientAccessPurpose::cases(), 'value'),
            array_map(fn (PatientAccessAction $action): string => $action->purpose()->value, PatientAccessAction::cases()));
        $this->assertDatabaseCount('patient_access_events', 6);
    }

    public function test_events_cannot_be_mass_assigned_changed_or_deleted(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $event = PatientAccessEvent::factory()->forContext($patient, $branch, $actor)->create()->refresh();
        $original = $event->getRawOriginal();

        $this->assertThrows(fn () => PatientAccessEvent::query()->create(['clinic_id' => 50]), MassAssignmentException::class);
        $this->assertThrows(fn () => $event->fill(['result' => 'denied']), MassAssignmentException::class);
        $this->assertThrows(fn () => $event->forceFill(['result' => PatientAccessResult::Denied])->save(), LogicException::class);
        $this->assertThrows(fn () => $event->delete(), LogicException::class);
        // Quiet writes skip model events; the database triggers still refuse them.
        $this->assertThrows(fn () => $event->saveQuietly(), QueryException::class);
        $this->assertThrows(fn () => $event->deleteQuietly(), QueryException::class);
        $this->assertThrows(fn () => PatientAccessEvent::query()->update(['result' => 'denied']), QueryException::class);
        $this->assertThrows(fn () => PatientAccessEvent::query()->delete(), QueryException::class);

        $this->assertSame($original, PatientAccessEvent::query()->sole()->getRawOriginal());
    }

    public function test_relationships_and_fixtures_stay_inside_the_clinic(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        [$foreignPatient, $foreignBranch] = $this->context(51);
        $event = PatientAccessEvent::factory()->forContext($patient, $branch, $actor)->create();

        $probe = (new PatientAccessEvent)->forceFill(['clinic_id' => 50, 'patient_id' => $foreignPatient->id, 'branch_id' => $foreignBranch->id]);
        $this->assertNull($probe->patient);
        $this->assertNull($probe->branch);
        $loaded = PatientAccessEvent::query()->with(['patient', 'branch'])->sole();
        $this->assertTrue($loaded->patient->is($patient));
        $this->assertTrue($loaded->branch->is($branch));
        $this->assertSame($event->id, PatientAccessEvent::query()->whereHas('patient')->whereHas('branch')->sole()->id);

        $this->assertThrows(
            fn () => PatientAccessEvent::factory()->forContext($patient, $foreignBranch, $actor)->create(),
            LogicException::class,
        );
        $this->assertDatabaseCount('patient_access_events', 1);
    }

    /** @return array{Patient, ClinicBranch, User} */
    private function context(int $clinicId): array
    {
        $this->ensureClinic($clinicId);
        $branch = ClinicBranch::query()->findOrFail(DB::table('clinic_branches')
            ->insertGetId(['clinic_id' => $clinicId, 'code' => 'PAE', 'name' => 'Fixture branch']));
        $actor = User::factory()->create(['scope' => 'clinic']);
        $patient = Patient::factory()->registeredAt($branch, $actor, 'PT-000001')->create();

        return [$patient, $branch, $actor];
    }
}

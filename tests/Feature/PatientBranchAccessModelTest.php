<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class PatientBranchAccessModelTest extends TestCase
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

    public function test_configuration_casts_and_relationships_match_the_approved_table(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $grant = PatientBranchAccess::factory()->forContext($patient, $branch, $actor)->create()->refresh();

        $this->assertSame('patient_branch_access', $grant->getTable());
        $this->assertSame('id', $grant->getKeyName());
        $this->assertSame('int', $grant->getKeyType());
        $this->assertTrue($grant->getIncrementing());
        $this->assertFalse($grant->usesTimestamps());
        $this->assertSame([
            'id', 'clinic_id', 'patient_id', 'branch_id', 'grant_basis', 'purpose',
            'grant_status', 'granted_by', 'granted_at', 'expires_at', 'revoked_by', 'revoked_at',
        ], Schema::getColumnListing($grant->getTable()));
        foreach (['id', 'clinic_id', 'patient_id', 'branch_id', 'granted_by'] as $column) {
            $this->assertIsInt($grant->{$column});
        }
        foreach (['granted_at', 'expires_at'] as $column) {
            $this->assertInstanceOf(CarbonImmutable::class, $grant->{$column});
            $this->assertSame(0, $grant->{$column}->getOffset());
            $this->assertSame($grant->{$column}->format('Y-m-d H:i:s'), $grant->getRawOriginal($column));
        }
        $probe = new PatientBranchAccess;
        $probe->forceFill(['granted_at' => '2026-12-07T12:30:00+04:30']);
        $this->assertSame('2026-12-07 08:00:00', $probe->getAttributes()['granted_at']);

        foreach (['clinic', 'patient', 'branch', 'grantedBy', 'revokedBy'] as $relation) {
            $this->assertInstanceOf(BelongsTo::class, $grant->{$relation}());
        }
        $this->assertSame(50, $grant->clinic->id);
        $this->assertTrue($grant->patient->is($patient));
        $this->assertTrue($grant->branch->is($branch));
        $this->assertTrue($grant->grantedBy->is($actor));
        $this->assertNull($grant->revokedBy);
        $this->assertNull($grant->revoked_by);
        $this->assertNull($grant->revoked_at);

        $revoker = User::factory()->create(['scope' => 'clinic']);
        $grant->forceFill(['grant_status' => 'revoked', 'revoked_by' => $revoker->id, 'revoked_at' => now('UTC')])->saveOrFail();
        $grant = $grant->fresh(['revokedBy']);
        $this->assertSame($revoker->id, $grant->revoked_by);
        $this->assertTrue($grant->revokedBy->is($revoker));
        $this->assertInstanceOf(CarbonImmutable::class, $grant->revoked_at);
    }

    public function test_lazy_eager_and_existence_queries_respect_clinic_ownership(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        [$otherPatient, $otherBranch, $otherActor] = $this->context(51);
        $first = PatientBranchAccess::factory()->forContext($patient, $branch, $actor)->create();
        $second = PatientBranchAccess::factory()->forContext($otherPatient, $otherBranch, $otherActor)->create();

        $forged = (new PatientBranchAccess)->forceFill([
            'clinic_id' => 50, 'patient_id' => $otherPatient->id, 'branch_id' => $otherBranch->id,
        ]);
        $this->assertNull($forged->patient);
        $this->assertNull($forged->branch);
        $first->newCollection([$first, $forged, $second])->load(['patient', 'branch']);
        $this->assertTrue($first->patient->is($patient));
        $this->assertTrue($second->branch->is($otherBranch));
        $this->assertNull($forged->patient);
        $this->assertNull($forged->branch);
        $this->assertSame([$first->id], PatientBranchAccess::whereHas('patient', fn ($query) => $query->whereKey($patient->id))
            ->whereHas('branch', fn ($query) => $query->whereKey($branch->id))->pluck('id')->all());

        $this->expectException(LogicException::class);
        $first->patient()->associate($otherPatient);
    }

    public function test_model_and_database_preserve_history_and_protect_actor_fields(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        $grant = PatientBranchAccess::factory()->forContext($patient, $branch, $actor)->create();
        $this->assertSame(['*'], $grant->getGuarded());
        foreach (['id', 'clinic_id', 'patient_id', 'branch_id', 'granted_by', 'revoked_by', 'grant_status'] as $field) {
            try {
                $grant->fill([$field => 9]);
                $this->fail("The grant accepted mass assignment of {$field}.");
            } catch (MassAssignmentException) {
                $this->assertFalse($grant->isDirty($field));
            }
        }
        try {
            $grant->forceFill(['purpose' => 'follow_up'])->save();
            $this->fail('The grant allowed editing immutable issuance information.');
        } catch (LogicException) {
            $this->assertSame('care', $grant->refresh()->purpose);
        }
        try {
            $grant->delete();
            $this->fail('The grant allowed physical deletion.');
        } catch (LogicException) {
            $this->assertDatabaseHas('patient_branch_access', ['id' => $grant->id]);
        }
        try {
            $grant->forceFill(['grant_status' => 'revoked'])->save();
            $this->fail('SQLite accepted revocation without an actor and time.');
        } catch (QueryException) {
            $this->assertSame('active', $grant->refresh()->grant_status);
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_factory_refuses_cross_clinic_parents_and_non_test_environment(): void
    {
        [$patient, $branch, $actor] = $this->context(50);
        [, $otherBranch] = $this->context(51);
        try {
            PatientBranchAccess::factory()->forContext($patient, $otherBranch, $actor)->create();
            $this->fail('The factory accepted a cross-clinic branch.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('same-clinic parents', $exception->getMessage());
        }

        app()->instance('env', 'local');
        try {
            PatientBranchAccess::factory()->forContext($patient, $branch, $actor)->create();
            $this->fail('The factory accepted a non-testing environment.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('in-memory SQLite', $exception->getMessage());
        } finally {
            app()->instance('env', 'testing');
        }
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    /** @return array{Patient, ClinicBranch, User} */
    private function context(int $clinicId): array
    {
        $this->ensureClinic($clinicId);
        $branchId = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinicId, 'code' => 'PBA', 'name' => 'Fixture branch',
        ]);
        $branch = ClinicBranch::query()->findOrFail($branchId);
        $actor = User::factory()->create(['scope' => 'clinic']);
        $patient = Patient::factory()->registeredAt($branch, $actor, 'PT-000001')->create();

        return [$patient, $branch, $actor];
    }
}

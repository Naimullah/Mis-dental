<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\PatientBranchAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PatientBranchAccessServiceTest extends TestCase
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

    public function test_production_abilities_are_registered_but_direct_calls_fail_closed(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $this->actingAs($actor);
        $service = app(PatientBranchAccessService::class);
        foreach ([
            PatientBranchAccessService::GRANT => fn () => $service->grant(50, $branch->id, $patient->id, $branch->id, $this->input()),
            PatientBranchAccessService::VIEW => fn () => $service->retrieve(50, $branch->id, 1),
            PatientBranchAccessService::REVOKE => fn () => $service->revoke(50, $branch->id, 1),
        ] as $ability => $operation) {
            $this->assertTrue(Gate::has($ability));
            $this->denied($operation, 403);
        }
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    public function test_grant_revocation_and_fresh_regrant_sign_audit_and_keep_history(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $this->actingAs($actor);
        $this->defineAbilities($actor);
        $service = app(PatientBranchAccessService::class);
        $input = $this->input();
        $grant = $service->grant(50, $branch->id, $patient->id, $branch->id, $input);
        $this->assertSame($actor->id, $grant->granted_by);
        $this->assertSame('active', $grant->grant_status);
        $this->assertTrue($service->retrieve(50, $branch->id, $grant->id)->is($grant));
        $this->assertTrue($service->hasActiveGrant(50, $patient->id, $branch->id));
        $this->assertFalse($service->hasActiveGrant(51, $patient->id, $branch->id));
        $this->assertFalse($service->hasActiveGrant(50, $patient->id, $branch->id + 1));
        $this->invalid(fn () => $service->grant(50, $branch->id, $patient->id, $branch->id, $input), 'branch_id');

        Gate::define(PatientBranchAccessService::REVOKE, fn (): bool => false);
        $this->denied(fn () => $service->revoke(50, $branch->id, $grant->id), 403);
        $this->assertSame('active', $grant->refresh()->grant_status);
        $revoker = User::factory()->create(['scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert([
            'clinic_id' => 50, 'branch_id' => $branch->id, 'user_id' => $revoker->id,
            'starts_at' => now('UTC')->subDay()->toDateTimeString(), 'status' => 'active',
        ]);
        $this->actingAs($revoker);
        $this->defineAbilities($revoker);
        $revoked = $service->revoke(50, $branch->id, $grant->id);
        $this->assertSame('revoked', $revoked->grant_status);
        $this->assertSame($revoker->id, $revoked->revoked_by);
        $this->assertSame($actor->id, $revoked->granted_by);
        $this->assertDatabaseHas('audit_logs', [
            'entity_id' => (string) $grant->id, 'action' => 'patient_branch_access.revoked', 'actor_id' => $revoker->id,
        ]);
        $this->assertNotNull($revoked->revoked_at);
        $this->assertFalse($service->hasActiveGrant(50, $patient->id, $branch->id));
        $this->invalid(fn () => $service->revoke(50, $branch->id, $grant->id), 'grant');
        $this->invalid(fn () => $service->update(), 'request');

        Gate::define(PatientBranchAccessService::GRANT, fn (): bool => false);
        $this->denied(fn () => $service->grant(50, $branch->id, $patient->id, $branch->id, $input), 403);
        $this->assertDatabaseCount('patient_branch_access', 1);
        $this->actingAs($actor);
        $this->defineAbilities($actor);
        $fresh = $service->grant(50, $branch->id, $patient->id, $branch->id, $input);
        $this->assertNotSame($grant->id, $fresh->id);
        $this->assertSame('revoked', $grant->refresh()->grant_status);
        $this->assertSame($revoked->getRawOriginal('revoked_at'), $grant->getRawOriginal('revoked_at'));
        $this->assertDatabaseCount('patient_branch_access', 2);
        $this->assertSignedEvents(['granted', 'revoked', 'granted']);
    }

    public function test_wrong_scope_missing_membership_and_forged_actor_fields_are_rejected(): void
    {
        [$patient, $branch, $actor] = $this->context();
        [$otherPatient, $otherBranch] = $this->context(51);
        $this->actingAs($actor);
        $this->defineAbilities($actor);
        $service = app(PatientBranchAccessService::class);
        $input = $this->input();
        foreach ([
            fn () => $service->grant(50, $branch->id, $otherPatient->id, $branch->id, $input),
            fn () => $service->grant(50, $branch->id, $patient->id, $otherBranch->id, $input),
            fn () => $service->grant(99, $branch->id, $patient->id, $branch->id, $input),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A foreign patient or branch was accepted.');
            } catch (ModelNotFoundException) {
                $this->assertDatabaseCount('patient_branch_access', 0);
            }
        }
        $this->invalid(fn () => $service->grant(50, $branch->id, $patient->id, $branch->id, $input + ['granted_by' => 999]), 'request');
        $this->invalid(fn () => $service->grant(50, $branch->id, $patient->id, $branch->id, [...$input, 'grant_basis' => 'registration', 'purpose' => 'registration']), 'grant_basis');
        $this->actingAs(User::factory()->create(['scope' => 'clinic']));
        $this->denied(fn () => $service->grant(50, $branch->id, $patient->id, $branch->id, $input), 403);
    }

    public function test_expiry_cutoff_is_exclusive_and_reconciled_only_on_authorized_issuance(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $expiry = now('UTC')->subSeconds(2)->startOfSecond()->toImmutable();
        $first = PatientBranchAccess::factory()->forContext($patient, $branch, $actor)->create([
            'grant_basis' => 'registration', 'purpose' => 'registration',
            'granted_at' => $expiry->subDay(), 'expires_at' => $expiry,
        ]);
        $service = app(PatientBranchAccessService::class);
        $this->actingAs($actor);
        $this->defineAbilities($actor);
        $this->travelTo($first->granted_at->subSecond());
        $this->assertFalse($service->hasActiveGrant(50, $patient->id, $branch->id));
        $this->travelTo($first->granted_at);
        $this->assertTrue($service->hasActiveGrant(50, $patient->id, $branch->id));
        $this->travelTo($expiry->subSecond());
        $this->assertTrue($service->hasActiveGrant(50, $patient->id, $branch->id));
        $this->travelTo($expiry);
        $this->assertFalse($service->hasActiveGrant(50, $patient->id, $branch->id));
        $this->assertSame('active', $first->refresh()->grant_status);
        $second = $service->grant(50, $branch->id, $patient->id, $branch->id, $this->input());
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('expired', $first->refresh()->grant_status);
        $this->assertNull($first->revoked_by);
        $this->assertTrue($service->hasActiveGrant(50, $patient->id, $branch->id));
        $this->assertSignedEvents(['expired', 'granted']);
    }

    public function test_failed_audit_and_failed_insert_roll_back_grant_transactions(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $this->actingAs($actor);
        $this->defineAbilities($actor);
        $service = app(PatientBranchAccessService::class);
        $input = $this->input();
        $keys = ['audit.key' => config('audit.key'), 'app.key' => config('app.key')];
        config(['audit.key' => '', 'app.key' => '']);
        try {
            $service->grant(50, $branch->id, $patient->id, $branch->id, $input);
            $this->fail('A grant committed after audit signing failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('An audit signing key is required.', $exception->getMessage());
        } finally {
            config($keys);
        }
        $this->assertDatabaseCount('patient_branch_access', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $elapsed = PatientBranchAccess::factory()->forContext($patient, $branch, $actor)->create([
            'grant_basis' => 'registration', 'purpose' => 'registration',
            'granted_at' => now('UTC')->subDays(2), 'expires_at' => now('UTC')->subDay(),
        ]);
        DB::unprepared("CREATE TEMP TRIGGER step_07_fixture_fail_insert BEFORE INSERT ON patient_branch_access BEGIN SELECT RAISE(ABORT, 'fixture insertion failure'); END");
        try {
            $service->grant(50, $branch->id, $patient->id, $branch->id, $input);
            $this->fail('Expected a deliberate SQLite failure.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('fixture insertion failure', $exception->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER step_07_fixture_fail_insert');
        }
        $this->assertSame('active', $elapsed->refresh()->grant_status);
        $this->assertDatabaseCount('patient_branch_access', 1);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('audit_log_changes', 0);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        config(['audit.key' => '', 'app.key' => '']);
        try {
            $service->revoke(50, $branch->id, $elapsed->id);
            $this->fail('A revocation committed after audit signing failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('An audit signing key is required.', $exception->getMessage());
        } finally {
            config($keys);
        }
        $this->assertSame('active', $elapsed->refresh()->grant_status);
        $this->assertNull($elapsed->revoked_by);
        $this->assertNull($elapsed->revoked_at);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    private function defineAbilities(User $actor): void
    {
        foreach ([PatientBranchAccessService::VIEW, PatientBranchAccessService::GRANT, PatientBranchAccessService::REVOKE] as $ability) {
            Gate::define($ability, fn (User $user): bool => $user->is($actor));
        }
    }

    private function assertSignedEvents(array $events): void
    {
        $signer = app(AuditTrail::class);
        $logs = AuditLog::query()->where('entity_type', 'patient_branch_access')->get();
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'patient_branch_access.'.$event, $events), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue($signer->verify($log));
        }
        $details = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        $this->assertNotEmpty($details);
        foreach ($details as $detail) {
            $this->assertTrue($signer->verifyChange((array) $detail));
            $this->assertNotContains($detail->field, ['patient_id', 'patient_no', 'first_name', 'last_name', 'birth_date']);
        }
    }

    private function denied(callable $operation, int $status): void
    {
        try {
            $operation();
            $this->fail('The service did not deny an unauthorized call.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        } catch (AuthorizationException) {
            $this->assertSame(403, $status);
        }
    }

    private function invalid(callable $operation, string $field): void
    {
        try {
            $operation();
            $this->fail('The service accepted invalid grant data.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    /** @return array{Patient, ClinicBranch, User} */
    private function context(int $clinic = 50): array
    {
        $this->ensureClinic($clinic);
        $branchId = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'PBA', 'name' => 'Fixture']);
        $branch = ClinicBranch::query()->findOrFail($branchId);
        $actor = User::factory()->create(['scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert([
            'clinic_id' => $clinic, 'branch_id' => $branchId, 'user_id' => $actor->id,
            'starts_at' => now('UTC')->subDay()->toDateTimeString(), 'status' => 'active',
        ]);

        return [Patient::factory()->registeredAt($branch, $actor, 'PT-000001')->create(), $branch, $actor];
    }

    private function input(): array
    {
        return [
            'grant_basis' => 'manual_approval', 'purpose' => 'care',
            'expires_at' => now('UTC')->addDay()->toDateTimeString(),
        ];
    }
}

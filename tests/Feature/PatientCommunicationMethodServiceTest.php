<?php

namespace Tests\Feature;

use App\Http\Requests\Patients\PatientCommunicationMethodRequest;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientCommunicationMethod;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientCommunicationMethodService;
use App\Services\Patients\PatientService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PatientCommunicationMethodServiceTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::CREATE_PATIENTS, Permission::UPDATE_PATIENTS];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
    }

    public function test_create_update_primary_remove_and_restore_are_audited_without_values(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientCommunicationMethodService::class);

        $first = $service->create($staff, $branch, $patient, ['method_type' => 'phone', 'value' => ' ۰۷۰۰ 123-456 ', 'is_primary' => true]);
        $this->assertSame('0700123456', $first->normalized_value);
        $this->assertSame('۰۷۰۰ 123-456', $first->value);
        $second = $service->create($staff, $branch, $patient, ['method_type' => 'phone', 'value' => '+93 70 999 0000', 'is_primary' => true]);
        $this->assertSame('+93709990000', $second->normalized_value);
        $this->assertFalse($first->refresh()->is_primary);
        $this->assertTrue($second->refresh()->is_primary);

        DB::table('patient_communication_methods')->where('id', $first->id)->update(['verified_at' => now()]);
        $updated = $service->update($staff, $branch, $patient, $first->id, ['value' => '0700 123 457']);
        $this->assertSame('0700123457', $updated->normalized_value);
        $this->assertNull($updated->verified_at);
        $events = AuditLog::query()->where('entity_type', 'patient_communication_method')->count();
        $service->update($staff, $branch, $patient, $first->id, ['value' => '0700 123 457']);
        $this->assertSame($events, AuditLog::query()->where('entity_type', 'patient_communication_method')->count(), 'A no-op is not an event.');

        $service->remove($staff, $branch, $patient, $second->id);
        $this->assertSoftDeleted($second);
        $this->assertSame([$first->id], $service->visible($staff, $branch, $patient)->pluck('id')->all());
        $restored = $service->restore($staff, $branch, $patient, $second->id);
        $this->assertNull($restored->deleted_at);
        $this->assertFalse($restored->is_primary);

        $audit = app(AuditTrail::class);
        $logs = AuditLog::query()->where('entity_type', 'patient_communication_method')->get();
        $this->assertEqualsCanonicalizing([
            'patient_communication_method.created', 'patient_communication_method.created',
            'patient_communication_method.updated', 'patient_communication_method.updated',
            'patient_communication_method.removed', 'patient_communication_method.restored',
        ], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($staff->id, $log->actor_id);
            $this->assertTrue($audit->verify($log));
        }
        $details = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        foreach ($details as $detail) {
            $this->assertTrue($audit->verifyChange((array) $detail));
        }
        // Compare the recorded values only: signatures and identifiers are random text.
        $stored = json_encode([$details->pluck('old_value'), $details->pluck('new_value'), $details->pluck('field')], JSON_UNESCAPED_UNICODE);
        foreach (['0700', '999', '۰۷۰۰'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $stored);
        }
    }

    public function test_duplicates_invalid_values_and_restore_conflicts_are_refused(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientCommunicationMethodService::class);
        $email = $service->create($staff, $branch, $patient, ['method_type' => 'email', 'value' => 'Person@Example.invalid']);
        $this->assertSame('person@example.invalid', $email->normalized_value);

        $this->assertInvalid('value', fn () => $service->create($staff, $branch, $patient, ['method_type' => 'email', 'value' => 'person@example.invalid']));
        foreach ([['email', 'not-an-address'], ['phone', '123'], ['phone', 'call me'], ['whatsapp', str_repeat('1', 21)]] as [$type, $value]) {
            $this->assertInvalid('value', fn () => $service->create($staff, $branch, $patient, ['method_type' => $type, 'value' => $value]));
        }
        // Changing the type re-judges the stored value.
        $this->assertInvalid('value', fn () => $service->update($staff, $branch, $patient, $email->id, ['method_type' => 'phone']));

        $service->remove($staff, $branch, $patient, $email->id);
        $service->create($staff, $branch, $patient, ['method_type' => 'email', 'value' => 'person@example.invalid']);
        $this->assertInvalid('value', fn () => $service->restore($staff, $branch, $patient, $email->id));
        $this->assertDatabaseCount('patient_communication_methods', 2);
    }

    public function test_access_needs_sensitive_and_update_permission_in_the_patients_branch(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientCommunicationMethodService::class);
        $method = $service->create($staff, $branch, $patient, ['method_type' => 'phone', 'value' => '0700123456']);

        [$reader] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA], $branch->id);
        $this->assertSame(1, $service->visible($reader, $branch, $patient)->count());
        $this->assertForbidden(fn () => $service->create($reader, $branch, $patient, ['method_type' => 'phone', 'value' => '0700000000']));
        $this->assertForbidden(fn () => $service->remove($reader, $branch, $patient, $method->id));

        [$blind] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::UPDATE_PATIENTS], $branch->id);
        $this->assertForbidden(fn () => $service->visible($blind, $branch, $patient));
        $this->assertForbidden(fn () => $service->update($blind, $branch, $patient, $method->id, ['value' => '0700000001']));

        // Another clinic can neither read nor change the rows, with or without its own branch.
        [$foreigner, $foreignBranch] = $this->staffAt(51);
        $this->assertForbidden(fn () => $service->visible($foreigner, $branch, $patient));
        $this->assertMissing(fn () => $service->visible($foreigner, $foreignBranch, $patient));
        $this->assertMissing(fn () => $service->remove($foreigner, $foreignBranch, $patient, $method->id));

        // A method id cannot be reached through a different patient of the same branch.
        $sibling = app(PatientService::class)->register($staff, $branch, [
            'first_name' => 'Second', 'last_name' => 'Example', 'birth_date_precision' => 'unknown',
        ])['patient']->id;
        $this->assertMissing(fn () => $service->update($staff, $branch, $sibling, $method->id, ['value' => '0700000002']));
        $this->assertDatabaseHas('patient_communication_methods', ['id' => $method->id, 'normalized_value' => '0700123456', 'deleted_at' => null]);
    }

    public function test_closed_patients_are_read_only_and_a_failed_audit_rolls_the_write_back(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientCommunicationMethodService::class);
        $method = $service->create($staff, $branch, $patient, ['method_type' => 'phone', 'value' => '0700123456']);

        DB::unprepared("CREATE TRIGGER test_refuse_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
        try {
            $service->update($staff, $branch, $patient, $method->id, ['value' => '0700999999']);
            $this->fail('A change was saved without its audit record.');
        } catch (QueryException|RuntimeException) {
            $this->assertDatabaseHas('patient_communication_methods', ['id' => $method->id, 'normalized_value' => '0700123456']);
        }
        DB::unprepared('DROP TRIGGER test_refuse_audit');

        app(PatientService::class)->markDeceased($staff, $branch, $patient);
        $this->assertSame(1, $service->visible($staff, $branch, $patient)->count());
        $this->assertInvalid('status', fn () => $service->update($staff, $branch, $patient, $method->id, ['value' => '0700999999']));
        $this->assertInvalid('status', fn () => $service->remove($staff, $branch, $patient, $method->id));
    }

    public function test_request_rules_reject_wrong_shapes_and_unexpected_fields(): void
    {
        $check = function (array $input): array {
            $request = PatientCommunicationMethodRequest::create('/check', 'POST', $input);
            $validator = Validator::make($input, $request->rules());
            $validator->after($request->after()[0]);

            return array_keys($validator->errors()->toArray());
        };

        $this->assertSame([], $check(['method_type' => 'whatsapp', 'value' => '+93 70 123 4567', 'is_primary' => true]));
        $this->assertContains('method_type', $check(['method_type' => 'fax', 'value' => '0700123456']));
        $this->assertContains('value', $check(['method_type' => 'email', 'value' => 'nope']));
        $this->assertContains('value', $check(['method_type' => 'phone']));
        $this->assertContains('request', $check(['method_type' => 'phone', 'value' => '0700123456', 'patient_id' => 9, 'verified_at' => 'now']));
        $this->assertNotInstanceOf(PatientCommunicationMethod::class, $check([]));
    }

    /** @return array{0: User, 1: ClinicBranch, 2: int} */
    private function scene(int $clinic): array
    {
        [$staff, $branch] = $this->staffAt($clinic);
        $patient = app(PatientService::class)->register($staff, $branch, [
            'first_name' => 'Synthetic', 'last_name' => 'Example', 'birth_date_precision' => 'unknown',
        ])['patient']->id;

        return [$staff, $branch, $patient];
    }

    /**
     * @param  list<string>|null  $permissions
     * @return array{0: User, 1: ClinicBranch}
     */
    private function staffAt(int $clinic, ?array $permissions = null, ?int $existingBranch = null): array
    {
        $this->ensureClinic($clinic);
        $branch = $existingBranch ?? DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'TEST', 'name' => 'Test branch']);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic, 'branch_id' => $branch, 'user_id' => $staff->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'contact_staff_'.$staff->id, 'name' => 'Contact staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
        ]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert([
            'membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id,
        ]);

        return [$staff, ClinicBranch::query()->findOrFail($branch)];
    }

    private function assertInvalid(string $field, callable $call): void
    {
        try {
            $call();
            $this->fail("Accepted an invalid {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function assertForbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Access was not refused.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function assertMissing(callable $call): void
    {
        try {
            $call();
            $this->fail('A foreign record was reachable.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }
}

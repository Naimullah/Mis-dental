<?php

namespace Tests\Feature;

use App\Http\Requests\Patients\PatientContactRequest;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientContactService;
use App\Services\Patients\PatientContactValue;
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

class PatientContactServiceTest extends TestCase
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

    public function test_values_are_normalised_in_one_place(): void
    {
        $this->assertSame('+93700123456', PatientContactValue::phone(' +۹۳ (700) 123-456 '));
        $this->assertSame('+14155550123', PatientContactValue::phone('+1.415.555.0123'));
        foreach (['0700123456', '93700123456', '+0700123456', '+93 7', '+9370012345678901', '+93700abc456', ''] as $bad) {
            $this->assertNull(PatientContactValue::phone($bad), $bad);
        }
        $this->assertSame('person@example.invalid', PatientContactValue::email(' Person@Example.invalid '));
        $this->assertNull(PatientContactValue::email('not-an-address'));
        $this->assertSame('احمد زی', PatientContactValue::name("  احمد \u{00A0} زی "));
        $this->assertNull(PatientContactValue::name('   '));
        $this->assertSame(PatientContactValue::nameKey('ÄLI'), PatientContactValue::nameKey('äli'));
        $this->assertSame('+93700', PatientContactValue::phoneTerm(' +۹۳ 700'));
        foreach (['Person_01', 'ali@example', '%'] as $text) {
            $this->assertSame('', PatientContactValue::phoneTerm($text), $text);
        }
    }

    public function test_create_update_primary_remove_and_restore_are_audited_without_values(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientContactService::class);

        $first = $service->create($staff, $branch, $patient, $this->input(['contact_name' => '  Zarmina  Example ', 'phone' => '+۹۳ 700 123 456', 'is_primary' => true, 'is_emergency' => true]));
        $this->assertSame('Zarmina Example', $first->contact_name);
        $this->assertSame('+93700123456', $first->phone_e164);
        $this->assertTrue($first->is_emergency);
        $second = $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Second Person', 'phone' => '+93 70 999 0000', 'is_primary' => true]));
        $this->assertFalse($first->refresh()->is_primary);
        $this->assertTrue($second->refresh()->is_primary);

        $updated = $service->update($staff, $branch, $patient, $first->id, ['email' => 'Zarmina@Example.invalid', 'phone' => null]);
        $this->assertNull($updated->phone_e164);
        $this->assertSame('zarmina@example.invalid', $updated->email);
        $events = AuditLog::query()->where('entity_type', 'patient_contact')->count();
        $service->update($staff, $branch, $patient, $first->id, ['email' => 'zarmina@example.invalid']);
        $this->assertSame($events, AuditLog::query()->where('entity_type', 'patient_contact')->count(), 'A no-op is not an event.');

        $service->remove($staff, $branch, $patient, $second->id);
        $this->assertSoftDeleted($second);
        $this->assertFalse($second->refresh()->is_primary);
        $this->assertSame([$first->id], $service->visible($staff, $branch, $patient)->pluck('id')->all());
        $restored = $service->restore($staff, $branch, $patient, $second->id);
        $this->assertNull($restored->deleted_at);
        $this->assertFalse($restored->is_primary);

        $audit = app(AuditTrail::class);
        $logs = AuditLog::query()->where('entity_type', 'patient_contact')->get();
        $this->assertEqualsCanonicalizing([
            'patient_contact.created', 'patient_contact.created', 'patient_contact.updated', 'patient_contact.updated',
            'patient_contact.removed', 'patient_contact.restored',
        ], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($staff->id, $log->actor_id);
            $this->assertTrue($audit->verify($log));
        }
        $details = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        foreach ($details as $detail) {
            $this->assertTrue($audit->verifyChange([
                'audit_log_id' => (string) $detail->audit_log_id, 'field' => (string) $detail->field,
                'old_value' => $detail->old_value, 'new_value' => $detail->new_value, 'integrity_hash' => (string) $detail->integrity_hash,
            ]));
        }
        // Compare the recorded values only: signatures and identifiers are random text.
        $stored = json_encode([$details->pluck('old_value'), $details->pluck('new_value'), $details->pluck('field')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['Zarmina', 'Second', 'Example', '700', '999', 'invalid'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $stored);
        }
    }

    public function test_incomplete_invalid_and_duplicate_contacts_are_refused(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientContactService::class);
        $contact = $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Äli Example', 'phone' => '+93700123456']));

        $this->assertInvalid('contact_name', fn () => $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'ÄLI EXAMPLE', 'phone' => '+93 700 123 456'])));
        // The same name by e-mail only conflicts once the e-mail matches a stored one.
        $other = $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Äli Example', 'phone' => '+93700000001', 'email' => 'a@example.invalid']));
        $this->assertInvalid('contact_name', fn () => $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'äli example', 'phone' => null, 'email' => 'A@example.invalid'])));
        // The same number under another name, or another number under the same name, is allowed.
        $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Different', 'phone' => '+93700123456']));
        $this->assertDatabaseCount('patient_contacts', 3);

        $this->assertInvalid('phone', fn () => $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'No Route', 'phone' => null])));
        foreach (['0700123456', '+93abc', '+0123456789'] as $phone) {
            $this->assertInvalid('phone', fn () => $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Bad Phone', 'phone' => $phone])));
        }
        $this->assertInvalid('email', fn () => $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Bad Email', 'phone' => null, 'email' => 'nope'])));
        $this->assertInvalid('contact_name', fn () => $service->create($staff, $branch, $patient, $this->input(['contact_name' => '   '])));
        // A partial update cannot leave the contact without any way to be reached.
        $this->assertInvalid('phone', fn () => $service->update($staff, $branch, $patient, $contact->id, ['phone' => null]));

        // Restoring a removed contact must not recreate a duplicate.
        $service->remove($staff, $branch, $patient, $other->id);
        $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Äli Example', 'phone' => '+93700000001']));
        $this->assertInvalid('contact_name', fn () => $service->restore($staff, $branch, $patient, $other->id));
        $this->assertDatabaseCount('patient_contacts', 4);
    }

    public function test_access_needs_sensitive_and_update_permission_in_the_patients_branch(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientContactService::class);
        $contact = $service->create($staff, $branch, $patient, $this->input());

        [$reader] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA], $branch->id);
        $this->assertSame(1, $service->visible($reader, $branch, $patient)->count());
        $this->assertForbidden(fn () => $service->create($reader, $branch, $patient, $this->input(['contact_name' => 'Other'])));
        $this->assertForbidden(fn () => $service->remove($reader, $branch, $patient, $contact->id));

        [$blind] = $this->staffAt(50, [Permission::VIEW_PATIENTS, Permission::UPDATE_PATIENTS], $branch->id);
        $this->assertForbidden(fn () => $service->visible($blind, $branch, $patient));
        $this->assertForbidden(fn () => $service->update($blind, $branch, $patient, $contact->id, ['contact_name' => 'Renamed']));

        // Another clinic can neither read nor change the rows, with or without its own branch.
        [$foreigner, $foreignBranch] = $this->staffAt(51);
        $this->assertForbidden(fn () => $service->visible($foreigner, $branch, $patient));
        $this->assertMissing(fn () => $service->visible($foreigner, $foreignBranch, $patient));
        $this->assertMissing(fn () => $service->remove($foreigner, $foreignBranch, $patient, $contact->id));

        // A contact id cannot be reached through a different patient of the same branch.
        $sibling = app(PatientService::class)->register($staff, $branch, [
            'first_name' => 'Second', 'last_name' => 'Example', 'birth_date_precision' => 'unknown',
        ])['patient']->id;
        $this->assertMissing(fn () => $service->update($staff, $branch, $sibling, $contact->id, ['contact_name' => 'Renamed']));
        $this->assertDatabaseHas('patient_contacts', ['id' => $contact->id, 'contact_name' => 'Synthetic Contact', 'deleted_at' => null]);
    }

    public function test_closed_patients_are_read_only_and_a_failed_audit_rolls_the_write_back(): void
    {
        [$staff, $branch, $patient] = $this->scene(50);
        $service = app(PatientContactService::class);
        $contact = $service->create($staff, $branch, $patient, $this->input());

        DB::unprepared("CREATE TRIGGER test_refuse_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
        try {
            $service->update($staff, $branch, $patient, $contact->id, ['contact_name' => 'Renamed']);
            $this->fail('A change was saved without its audit record.');
        } catch (QueryException|RuntimeException) {
            $this->assertDatabaseHas('patient_contacts', ['id' => $contact->id, 'contact_name' => 'Synthetic Contact']);
        }
        DB::unprepared('DROP TRIGGER test_refuse_audit');

        app(PatientService::class)->markDeceased($staff, $branch, $patient);
        $this->assertSame(1, $service->visible($staff, $branch, $patient)->count());
        $this->assertInvalid('status', fn () => $service->update($staff, $branch, $patient, $contact->id, ['contact_name' => 'Renamed']));
        $this->assertInvalid('status', fn () => $service->remove($staff, $branch, $patient, $contact->id));
        $this->assertInvalid('status', fn () => $service->create($staff, $branch, $patient, $this->input(['contact_name' => 'Late Addition'])));
    }

    public function test_request_rules_reject_wrong_shapes_and_unexpected_fields(): void
    {
        $check = function (array $input, string $method = 'POST'): array {
            $request = PatientContactRequest::create('/check', $method, $input);
            $validator = Validator::make($input, $request->rules());
            $validator->after($request->after()[0]);

            return array_keys($validator->errors()->toArray());
        };

        $this->assertSame([], $check($this->input(['email' => 'a@example.invalid', 'is_primary' => true, 'is_emergency' => false])));
        $this->assertSame([], $check($this->input(['phone' => null, 'email' => 'a@example.invalid'])));
        $this->assertContains('relationship', $check($this->input(['relationship' => 'neighbour'])));
        $this->assertContains('contact_type', $check($this->input(['contact_type' => 'personal'])));
        $this->assertContains('contact_name', $check($this->input(['contact_name' => '   '])));
        $this->assertContains('phone', $check($this->input(['phone' => '0700123456'])));
        $this->assertContains('phone', $check($this->input(['phone' => null])), 'A contact needs a phone or email.');
        $this->assertContains('email', $check($this->input(['email' => 'nope'])));
        $this->assertContains('request', $check($this->input(['patient_id' => 9, 'clinic_id' => 2, 'deleted_at' => 'now'])));
        $this->assertSame([], $check(['phone' => null], 'PATCH'), 'A partial update may omit fields; the service re-checks the result.');
        $this->assertContains('contact_name', $check(['contact_name' => ''], 'PATCH'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return array_replace([
            'contact_name' => 'Synthetic Contact', 'relationship' => 'sibling', 'contact_type' => 'relative',
            'phone' => '+93 700 123 456',
        ], $overrides);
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

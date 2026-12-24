<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\PaymentMethod;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\PaymentMethodService;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\Finance\PaymentMethodSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PaymentMethodAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/payment-methods';

    private const INPUT = ['code' => 'VOUCHER', 'english_name' => 'Voucher', 'is_active' => true];

    private const EDIT = ['english_name' => 'Gift voucher', 'is_active' => false];

    private const ALL = [Permission::VIEW_PAYMENT_METHODS, Permission::CREATE_PAYMENT_METHODS, Permission::UPDATE_PAYMENT_METHODS,
        Permission::ARCHIVE_PAYMENT_METHODS, Permission::RESTORE_PAYMENT_METHODS];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(PermissionCatalog::class)->sync(true);
    }

    private function grant(int $role, string $code): void
    {
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', $code)->sole()->id]);
    }

    /** @param list<string> $codes */
    private function login(array $codes = self::ALL): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'pm_'.$user->id, 'name' => 'Payment '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ($codes as $code) {
            $this->grant($role, $code);
        }
        $this->actingAs($user);

        return $user;
    }

    public function test_create_update_archive_restore_and_signed_changes(): void
    {
        $user = $this->login();
        $url = self::URL.'/VOUCHER';
        $this->postJson(self::URL, ['code' => ' voucher ', 'english_name' => ' Voucher ', 'is_active' => true])->assertCreated()->assertJson(self::INPUT);
        $this->patchJson($url.'/archive')->assertUnprocessable();
        $this->putJson($url, self::EDIT)->assertOk()->assertJson(self::EDIT);
        $this->putJson($url, self::EDIT)->assertOk();
        $this->patchJson($url.'/archive')->assertOk();
        $this->assertSoftDeleted('payment_methods', ['code' => 'VOUCHER']);
        $this->putJson($url, self::EDIT)->assertNotFound();
        $this->postJson(self::URL, self::INPUT)->assertUnprocessable();
        $this->patchJson($url.'/restore', ['is_active' => true])->assertUnprocessable();
        $this->patchJson($url.'/restore')->assertOk()->assertJson(['is_active' => false, 'deleted_at' => null]);
        $this->patchJson($url.'/restore')->assertNotFound();
        $this->deleteJson($url)->assertMethodNotAllowed();
        $logs = AuditLog::where('entity_type', 'payment_method')->where('entity_id', 'VOUCHER')->get();
        $this->assertCount(4, $logs);
        foreach (['created', 'updated', 'archived', 'restored'] as $action) {
            $log = $logs->sole('action', 'payment_method.'.$action);
            $this->assertSame($user->id, $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $changes = DB::table('audit_log_changes')->where('audit_log_id', $log->id)->get();
            $this->assertNotEmpty($changes);
            foreach ($changes as $change) {
                $this->assertTrue(app(AuditTrail::class)->verifyChange([
                    'audit_log_id' => $change->audit_log_id,
                    'field' => $change->field,
                    'old_value' => $change->old_value,
                    'new_value' => $change->new_value,
                    'integrity_hash' => $change->integrity_hash,
                ]));
            }
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'is_active', 'old_value' => '1', 'new_value' => '0']);
    }

    public function test_separate_creator_and_editor_grants_record_exact_persisted_changes(): void
    {
        $creator = $this->login([Permission::VIEW_PAYMENT_METHODS, Permission::CREATE_PAYMENT_METHODS]);
        $this->postJson(self::URL, self::INPUT)->assertCreated();
        $this->assertDatabaseHas('payment_methods', self::INPUT);
        $url = self::URL.'/VOUCHER';
        $this->putJson($url, self::EDIT)->assertForbidden();

        $editor = $this->login([Permission::VIEW_PAYMENT_METHODS, Permission::UPDATE_PAYMENT_METHODS]);
        $this->postJson(self::URL, [...self::INPUT, 'code' => 'SECOND'])->assertForbidden();
        $this->putJson($url, self::EDIT)->assertOk();
        $this->assertDatabaseHas('payment_methods', ['code' => 'VOUCHER', ...self::EDIT, 'deleted_at' => null]);
        $this->assertDatabaseMissing('payment_methods', ['code' => 'SECOND']);

        $logs = AuditLog::where('entity_type', 'payment_method')->where('entity_id', 'VOUCHER')->get();
        $this->assertCount(2, $logs);
        foreach ([
            'created' => [$creator->id, ['code' => [null, 'VOUCHER'], 'english_name' => [null, 'Voucher'], 'is_active' => [null, '1']]],
            'updated' => [$editor->id, ['english_name' => ['Voucher', 'Gift voucher'], 'is_active' => ['1', '0']]],
        ] as $action => [$actor, $expected]) {
            $log = $logs->sole('action', 'payment_method.'.$action);
            $this->assertSame($actor, $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($expected, DB::table('audit_log_changes')->where('audit_log_id', $log->id)
                ->orderBy('field')->get()->mapWithKeys(fn ($row) => [$row->field => [$row->old_value, $row->new_value]])->all());
        }
    }

    public function test_update_rolls_back_if_change_recording_fails(): void
    {
        $actor = $this->login();
        $this->postJson(self::URL, self::INPUT)->assertCreated();
        DB::unprepared("CREATE TRIGGER reject_update_change BEFORE INSERT ON audit_log_changes WHEN NEW.field = 'is_active' BEGIN SELECT RAISE(ABORT, 'Change unavailable'); END");
        try {
            app(PaymentMethodService::class)->update($actor, 'VOUCHER', self::EDIT);
            $this->fail('Expected update audit failure');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Change unavailable', $error->getMessage());
        }
        $this->assertDatabaseHas('payment_methods', self::INPUT);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'payment_method.updated']);
        $this->assertDatabaseMissing('audit_log_changes', ['field' => 'english_name', 'new_value' => 'Gift voucher']);
    }

    public function test_default_deny_and_independent_grants_before_validation(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->login([]);
        $this->getJson(self::URL)->assertForbidden();
        $this->login([Permission::CREATE_PAYMENT_METHODS]);
        $this->postJson(self::URL, self::INPUT)->assertForbidden();
        $viewer = $this->login([Permission::VIEW_PAYMENT_METHODS]);
        $this->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, [])->assertForbidden();
        $this->putJson(self::URL.'/CASH', [])->assertForbidden();
        $this->patchJson(self::URL.'/CASH/archive')->assertForbidden();
        $this->patchJson(self::URL.'/CASH/restore')->assertForbidden();
        $this->expectException(HttpException::class);
        app(PaymentMethodService::class)->create($viewer, self::INPUT);
    }

    public function test_validation_and_protected_methods(): void
    {
        $this->login();
        foreach (['code' => '1invalid', 'english_name' => str_repeat('x', 161), 'is_active' => 'yes', 'clinic_id' => 1, 'deleted_at' => now()->toDateTimeString()] as $key => $value) {
            $this->postJson(self::URL, [...self::INPUT, $key => $value])->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->postJson(self::URL, [...self::INPUT, 'code' => 'CASH'])->assertUnprocessable();
        $this->seed(PaymentMethodSeeder::class);
        $this->putJson(self::URL.'/CASH', self::INPUT)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->putJson(self::URL.'/CASH', ['english_name' => 'Cash', 'is_active' => false])->assertOk();
        $this->patchJson(self::URL.'/CASH/archive')->assertUnprocessable();
    }

    public function test_archive_checks_retained_payments_and_unknown_layouts(): void
    {
        $this->login();
        $method = PaymentMethod::factory()->inactive()->create();
        $url = self::URL.'/'.$method->code.'/archive';
        Schema::rename('patient_payments', 'retained_payments');
        Schema::create('patient_payments', fn ($table) => $table->id());
        $this->patchJson($url)->assertUnprocessable();
        Schema::table('patient_payments', fn ($table) => $table->string('payment_method'));
        DB::table('patient_payments')->insert(['payment_method' => $method->code]);
        $this->patchJson($url)->assertUnprocessable();
        $this->assertFalse($method->fresh()->trashed());
        Schema::drop('patient_payments');
        Schema::rename('retained_payments', 'patient_payments');
    }

    public function test_audit_failure_rolls_back_both_method_and_log(): void
    {
        $user = $this->login();
        DB::unprepared("CREATE TRIGGER reject_method_change BEFORE INSERT ON audit_log_changes BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
        try {
            app(PaymentMethodService::class)->create($user, self::INPUT);
            $this->fail('Expected audit failure');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Audit unavailable', $error->getMessage());
        }
        $this->assertDatabaseMissing('payment_methods', ['code' => 'VOUCHER']);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'payment_method']);
    }

    public function test_branch_membership_can_only_read_active_catalog(): void
    {
        $this->ensureClinic(1);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 1, 'code' => 'MAIN', 'name' => 'Main', 'status' => 'draft']);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 1, 'branch_id' => $branch, 'user_id' => $staff->id, 'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'pm_staff', 'name' => 'Staff', 'scope' => 'clinic', 'clinic_id' => 1, 'is_system' => false]);
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);
        $url = "/clinics/1/branches/{$branch}/payment-methods";
        $this->actingAs($staff)->getJson($url)->assertForbidden();
        $this->grant($role, Permission::BRANCH_VIEW_PAYMENT_METHODS);
        PaymentMethod::factory()->create(self::INPUT);
        PaymentMethod::factory()->inactive()->create();
        $this->get($url.'?status=archived')->assertInertia(fn ($page) => $page->component('payment-methods/index')
            ->where('paymentMethodsUrl', $url)->where('financialAccountsUrl', null)->where('catalogOnly', true)->where('abilities.store', false)
            ->where('filters.status', 'active')->has('methods.data', 1)->where('methods.data.0.code', 'VOUCHER'));
        $this->getJson($url)->assertOk()->assertExactJson([['code' => 'VOUCHER', 'english_name' => 'Voucher']]);
        $this->getJson("/clinics/2/branches/{$branch}/payment-methods")->assertNotFound();
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, self::INPUT)->assertForbidden();
        DB::table('user_branch_roles')->where('membership_id', $member)->delete();
        $this->getJson($url)->assertForbidden();
    }

    public function test_screen_abilities_denial_and_inertia_form_redirects(): void
    {
        $this->login([]);
        $this->get(self::URL)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->login([Permission::VIEW_PAYMENT_METHODS]);
        $this->get(self::URL)->assertInertia(fn ($page) => $page->component('payment-methods/index')
            ->where('can.viewPaymentMethods', true)->where('abilities.update', false)->where('abilities.store', false)
            ->where('catalogOnly', false)->where('filters.sort', 'code')->where('filters.status', 'all')
            ->where('filters.direction', 'asc')->has('methods.data', 0));
        $this->login();
        $this->from(self::URL)->post(self::URL, self::INPUT)->assertRedirect(self::URL);
        $this->from(self::URL)->post(self::URL, self::INPUT)->assertSessionHasErrors('code');
        $this->get(self::URL)->assertInertia(fn ($page) => $page->where('abilities.archive', true)
            ->where('abilities.restore', true)->where('methods.data.0.code', 'VOUCHER'));
    }

    public function test_filtered_paginated_listing(): void
    {
        $this->login();
        PaymentMethod::factory()->count(21)->create();
        PaymentMethod::factory()->inactive()->create(['english_name' => 'Other']);
        $this->getJson(self::URL.'?q=test&status=active&sort=english_name&page=2')->assertOk()->assertJsonPath('total', 21)->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'?sort=bad')->assertUnprocessable();
    }
}

<?php

namespace Tests\Feature;

use App\Enums\BranchStatus;
use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicStatus;
use App\Enums\SubscriptionPlanStatus;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\BranchService;
use App\Services\Clinics\ClinicLegalEntityService;
use App\Services\Clinics\ClinicService;
use App\Services\ClinicSubscriptionQuery;
use App\Services\ClinicSubscriptions;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use App\Services\SubscriptionPlanPrices;
use App\Services\SubscriptionPlans;
use Database\Seeders\ClinicAdminSeeder;
use Database\Seeders\ClinicSubAdminSeeder;
use Database\Seeders\PlatformAdminSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdministratorSeederTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Disposable-test-password-25!';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        config([
            'audit.key' => 'disposable-test-signing-key',
            'role-permissions.owner_user_id' => $owner->id,
            'accounts.maintainer_ids' => [(string) $owner->id],
            'admin-seeders.clinic_code' => 'TEST-50',
            'admin-seeders.branch_code' => 'SATELLITE',
        ]);
        foreach ([
            'platform_admin' => 'platform.admin@example.test',
            'clinic_admin' => 'clinic.admin@example.test',
            'clinic_sub_admin' => 'clinic.subadmin@example.test',
        ] as $code => $email) {
            config(["admin-seeders.$code.email" => $email, "admin-seeders.$code.password" => self::PASSWORD]);
        }

        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        $plan = DB::table('subscription_plans')->insertGetId(['code' => 'SEED-TEST', 'name' => 'Seeder test']);
        DB::table('subscription_plans')->where('id', $plan)->update(['status' => 'active']);

        foreach ([50, 51] as $clinicId) {
            $this->ensureClinic($clinicId);
            $entity = DB::table('clinic_legal_entities')->insertGetId([
                'clinic_id' => $clinicId, 'country_code' => 'AF', 'legal_name' => 'Seeder test clinic',
                'registration_number' => (string) $clinicId, 'registration_status' => 'registered',
                'registered_at' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (['MAIN', 'SATELLITE'] as $branch) {
                DB::table('clinic_branches')->insert([
                    'clinic_id' => $clinicId, 'code' => $branch, 'name' => $branch,
                    'status' => 'active', 'legal_entity_id' => $entity, 'is_main_branch' => $branch === 'MAIN',
                    'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul', 'currency_code' => 'AFN', 'default_locale_code' => 'en',
                ]);
            }
            DB::table('clinics')->where('id', $clinicId)->update(['status' => 'active']);
            DB::table('clinic_subscriptions')->insert([
                'clinic_id' => $clinicId, 'plan_id' => $plan,
                'starts_at' => now()->utc()->subDay()->toDateTimeString(),
                'expires_at' => now()->utc()->addDay()->toDateTimeString(),
                'grace_until' => now()->utc()->addDays(2)->toDateTimeString(),
            ]);
        }
    }

    public function test_super_administrator_uses_configured_identity_and_english_and_reports_an_unchanged_rerun(): void
    {
        config([
            'admin-seeders.clinic_admin.name' => 'Local Clinic Administrator',
            'admin-seeders.clinic_admin.username' => '  Local.Clinic.Admin  ',
        ]);
        $this->travel(36)->hours();
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => ClinicAdminSeeder::class]));
        $this->assertStringContainsString('Clinic Super Administrator created', Artisan::output());
        $account = $this->account('local.clinic.admin');
        $this->assertSame('Local Clinic Administrator', $account->name);
        $this->assertSame('en', $account->locale_code);
        $this->assertFalse($account->hasVerifiedEmail());
        $this->assertDatabaseHas('user_branch_memberships', [
            'user_id' => $account->id,
            'clinic_id' => 50,
            'branch_id' => ClinicBranch::query()->where(['clinic_id' => 50, 'code' => 'MAIN'])->sole()->id,
            'is_primary' => true,
        ]);

        config(['admin-seeders.clinic_admin.name' => 'Different Display Name']);
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => ClinicAdminSeeder::class]));
        $this->assertStringContainsString('already provisioned', Artisan::output());
        $this->assertSame('Local Clinic Administrator', $account->fresh()->name);
        $this->assertDatabaseCount('user_branch_memberships', 1);
        $this->assertDatabaseCount('user_branch_roles', 1);
    }

    public function test_super_administrator_requires_the_existing_role_and_valid_main_branch_configuration(): void
    {
        DB::table('currencies')->where('code', 'AFN')->update(['is_active' => false]);
        $this->assertValidationRejected(fn () => $this->seed(ClinicAdminSeeder::class), 'status');
        $this->assertDatabaseCount('users', 1);

        DB::table('currencies')->where('code', 'AFN')->update(['is_active' => true]);
        DB::table('roles')->where('code', 'clinic_admin')->delete();
        $this->assertRefused(ClinicAdminSeeder::class, 'System role clinic_admin is missing');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('user_branch_memberships', 0);
    }

    public function test_creation_is_signed_scoped_and_repeatable_without_changing_security_state(): void
    {
        $seeders = [PlatformAdminSeeder::class, ClinicAdminSeeder::class, ClinicSubAdminSeeder::class];
        $permissionCount = DB::table('permissions')->count();
        $rolePermissions = DB::table('role_permissions')->get()->all();
        $this->seed($seeders);

        $platform = $this->account('platform_admin');
        $clinic = $this->account('clinic_admin');
        $sub = $this->account('clinic_sub_admin');
        $this->assertSame('platform', $platform->scope);
        $this->assertSame(['platform_admin'], $platform->roles()->pluck('code')->all());
        $this->assertDatabaseHas('user_role_events', ['user_id' => $platform->id, 'action' => 'granted']);
        $this->assertDatabaseMissing('user_branch_memberships', ['user_id' => $platform->id]);
        $main = ClinicBranch::query()->where(['clinic_id' => 50, 'code' => 'MAIN'])->sole();
        $satellite = ClinicBranch::query()->where(['clinic_id' => 50, 'code' => 'SATELLITE'])->sole();
        $foreign = ClinicBranch::query()->where(['clinic_id' => 51, 'code' => 'SATELLITE'])->sole();
        $access = app(BranchMembershipAccess::class);
        $this->assertFalse($access->allows($platform, $main));
        $this->assertFalse($access->allows($clinic, $satellite));
        $this->assertFalse($access->allows($sub, $main));
        foreach ([[$clinic, $main], [$sub, $satellite]] as [$admin, $branch]) {
            $this->assertSame('clinic', $admin->scope);
            $this->assertFalse($admin->roles()->exists());
            $this->assertSame([], app(PlatformAccess::class)->permissionCodes($admin));
            $this->assertFalse($access->allows($admin, $foreign));
            $membership = $access->effectiveMembershipId($admin, $branch);
            $this->assertNotNull($membership);
            $this->assertDatabaseHas('user_branch_memberships', ['id' => $membership, 'is_primary' => true]);
            $this->assertSame([$admin->username], DB::table('user_branch_roles')
                ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
                ->where('membership_id', $membership)->pluck('roles.code')->all());
        }

        $auditCount = AuditLog::query()->count();
        foreach ([$platform, $clinic, $sub] as $account) {
            $this->assertTrue($account->is_active);
            $this->assertFalse($account->hasVerifiedEmail());
            $this->assertNull($account->two_factor_secret);
            $this->assertNull($account->two_factor_confirmed_at);
            $this->assertTrue(Hash::check(self::PASSWORD, $account->password));
            $account->forceFill([
                'email_verified_at' => now(), 'two_factor_secret' => 'test-only-secret',
                'two_factor_recovery_codes' => 'test-only-recovery-codes', 'two_factor_confirmed_at' => now(),
            ])->saveOrFail();
            config(["admin-seeders.{$account->username}.password" => null]);
        }
        $this->seed($seeders);
        foreach ([$platform, $clinic, $sub] as $account) {
            $stored = $account->fresh();
            $this->assertSame($account->password, $stored->password);
            $this->assertEquals($account->email_verified_at, $stored->email_verified_at);
            $this->assertEquals($account->two_factor_confirmed_at, $stored->two_factor_confirmed_at);
            $this->assertSame($account->two_factor_secret, $stored->two_factor_secret);
            $this->assertSame($account->two_factor_recovery_codes, $stored->two_factor_recovery_codes);
        }
        $this->assertDatabaseCount('users', 4);
        $this->assertDatabaseCount('user_roles', 1);
        $this->assertDatabaseCount('user_branch_memberships', 2);
        $this->assertDatabaseCount('user_branch_roles', 2);
        $this->assertDatabaseCount('permissions', $permissionCount);
        $this->assertEquals($rolePermissions, DB::table('role_permissions')->get()->all());
        $this->assertDatabaseCount('audit_logs', $auditCount);
        foreach (AuditLog::query()->get() as $event) {
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    /** @return array<string, array{class-string, string, mixed, string}> */
    public static function invalidConfiguration(): array
    {
        return [
            'missing password' => [PlatformAdminSeeder::class, 'admin-seeders.platform_admin.password', null, 'Configure a password'],
            'missing clinic administrator password' => [ClinicAdminSeeder::class, 'admin-seeders.clinic_admin.password', null, 'Configure a password'],
            'missing owner' => [PlatformAdminSeeder::class, 'role-permissions.owner_user_id', null, 'Configure ROLE_PERMISSION_OWNER_ID'],
            'missing clinic configuration' => [ClinicAdminSeeder::class, 'admin-seeders.clinic_code', null, 'Configure the seed clinic code'],
            'missing clinic' => [ClinicAdminSeeder::class, 'admin-seeders.clinic_code', 'MISSING', 'seed clinic must exist'],
            'missing branch configuration' => [ClinicSubAdminSeeder::class, 'admin-seeders.branch_code', null, 'Configure the seed clinic code'],
            'missing branch' => [ClinicSubAdminSeeder::class, 'admin-seeders.branch_code', 'MISSING', 'seed branch must exist'],
        ];
    }

    #[DataProvider('invalidConfiguration')]
    public function test_invalid_configuration_is_rejected(string $seeder, string $key, mixed $value, string $message): void
    {
        config([$key => $value]);
        $this->assertRefused($seeder, $message);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_conflicting_account_and_clinic_transfer_are_rejected(): void
    {
        User::factory()->create([
            'username' => 'platform_admin', 'email' => 'platform.admin@example.test', 'scope' => 'clinic',
        ]);
        $this->assertRefused(PlatformAdminSeeder::class, 'conflicts with the configured identity');
        $this->seed(ClinicSubAdminSeeder::class);
        config(['admin-seeders.clinic_code' => 'TEST-51']);
        $this->assertRefused(ClinicSubAdminSeeder::class, 'conflicts with the configured membership');
        $this->assertDatabaseCount('user_branch_memberships', 1);
        $this->assertDatabaseHas('user_branch_memberships', ['clinic_id' => 50]);
        $this->account('clinic_sub_admin')->forceFill(['is_active' => false])->saveOrFail();
        $this->assertRefused(ClinicSubAdminSeeder::class, 'conflicts with the configured identity');
        $this->assertFalse($this->account('clinic_sub_admin')->is_active);
    }

    public function test_clinic_eligibility_is_required(): void
    {
        $this->travel(2)->days();
        $this->assertRefused(ClinicAdminSeeder::class, 'must have current subscription coverage');
        $this->travelBack();
        DB::table('clinic_branches')->where(['clinic_id' => 50, 'code' => 'MAIN'])->update(['status' => 'suspended']);
        $this->assertRefused(ClinicAdminSeeder::class, 'seed branch must exist and be active');
        DB::table('clinics')->where('id', 50)->update(['status' => 'suspended']);
        $this->assertRefused(ClinicSubAdminSeeder::class, 'seed clinic must exist and be active');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_existing_onboarding_services_enable_both_clinic_administrators_on_one_main_branch(): void
    {
        $owner = User::query()->whereKey(config('role-permissions.owner_user_id'))->sole();
        $ownerBefore = $owner->getRawOriginal();
        $clinics = app(ClinicService::class);
        $branches = app(BranchService::class);
        $legal = app(ClinicLegalEntityService::class);
        $clinic = $clinics->create($owner, [
            'code' => 'TEST-BOOTSTRAP', 'name' => 'Disposable bootstrap clinic',
            'facility_type' => 'dental_clinic', 'ownership_type' => 'private', 'default_locale_code' => 'en',
        ]);
        $branch = ClinicBranch::query()->where('clinic_id', $clinic->id)->sole();
        $this->assertTrue($branch->is_main_branch);
        $this->assertSame(BranchStatus::Draft, $branch->status);
        config(['admin-seeders.clinic_code' => $clinic->code, 'admin-seeders.branch_code' => $branch->code]);

        $this->assertRefused(ClinicAdminSeeder::class, 'seed clinic must exist and be active');
        $this->assertValidationRejected(fn () => $clinics->activate($owner, $clinic->id), 'status');
        $this->assertValidationRejected(fn () => $branches->changeStatus($owner, $clinic->id, $branch->id, 'active'), 'status');

        $details = [
            'name' => $branch->name, 'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN', 'default_locale_code' => 'en',
        ];
        $legalDetails = ['country_code' => 'AF', 'legal_name' => 'Disposable legal entity'];
        $legal->save($owner, $clinic, null, $legalDetails);
        $entity = ClinicLegalEntity::query()->where('clinic_id', $clinic->id)->sole();
        $this->assertValidationRejected(
            fn () => $legal->transition($owner, $clinic, $entity->id, ClinicLegalEntityStatus::Registered),
            'registration_status',
        );
        $this->assertValidationRejected(
            fn () => $branches->update($owner, $clinic->id, $branch->id, $details + ['legal_entity_id' => $entity->id]),
            'legal_entity_id',
        );

        $legal->save($owner, $clinic, $entity->id, $legalDetails + [
            'registration_number' => 'TEST-BOOTSTRAP', 'registered_at' => '2026-01-01',
        ]);
        $legal->transition($owner, $clinic, $entity->id, ClinicLegalEntityStatus::Registered);
        $this->assertDatabaseHas('clinic_legal_entities', [
            'id' => $entity->id, 'registration_status' => ClinicLegalEntityStatus::Registered->value,
        ]);

        $plans = app(SubscriptionPlans::class);
        $plans->create($owner, 'BOOTSTRAP-TEST', 'Disposable bootstrap plan');
        $plan = SubscriptionPlan::query()->where('code', 'BOOTSTRAP-TEST')->sole();
        $start = now()->utc()->addHour()->startOfMinute();
        $term = ['plan_id' => $plan->id, 'starts_at' => $start->toDateTimeString(), 'expires_at' => $start->addDay()->toDateTimeString()];
        $subscriptions = app(ClinicSubscriptions::class);
        $this->assertValidationRejected(fn () => $subscriptions->assign($owner, $clinic, $term), 'plan_id');
        $price = app(SubscriptionPlanPrices::class)->create($owner, $plan, [
            'country_code' => 'AF',
            'currency_code' => 'AFN',
            'billing_period_months' => 12,
            'amount' => '0.00',
            'effective_from' => $start->toDateString(),
        ]);
        $this->assertDatabaseHas('subscription_plan_prices', ['id' => $price->id, 'amount' => 0]);
        $plans->changeStatus($owner, $plan, SubscriptionPlanStatus::Active);
        $subscriptions->assign($owner, $clinic, $term);
        $this->assertNull(app(ClinicSubscriptionQuery::class)->coverage($clinic, now()));
        $this->travelTo($start);
        $coverage = app(ClinicSubscriptionQuery::class)->coverage($clinic, $start);
        $this->assertNotNull($coverage);
        $this->assertSame('current', $coverage->stateAt(now()));
        $this->assertDatabaseHas('subscription_events', ['clinic_subscription_id' => $coverage->id, 'actor_user_id' => $owner->id]);

        $branches->update($owner, $clinic->id, $branch->id, $details + ['legal_entity_id' => $entity->id]);
        $branches->changeStatus($owner, $clinic->id, $branch->id, 'active');
        $this->assertSame(ClinicStatus::Draft, $clinic->fresh()->status);
        $clinics->activate($owner, $clinic->id);
        $this->assertSame(ClinicStatus::Active, $clinic->fresh()->status);
        $this->assertSame(BranchStatus::Active, $branch->fresh()->status);

        // A draft sibling is ineligible even while the clinic and its subscription are active.
        $draft = $branches->create($owner, $clinic->id, ['code' => 'DRAFT', 'name' => 'Disposable draft branch']);
        config(['admin-seeders.branch_code' => $draft->code]);
        $this->assertRefused(ClinicSubAdminSeeder::class, 'seed branch must exist and be active');
        config(['admin-seeders.branch_code' => $branch->code]);
        $this->seed([PlatformAdminSeeder::class, ClinicAdminSeeder::class, ClinicSubAdminSeeder::class]);
        foreach (['clinic_admin', 'clinic_sub_admin'] as $username) {
            $this->assertDatabaseHas('user_branch_memberships', [
                'user_id' => $this->account($username)->id, 'clinic_id' => $clinic->id, 'branch_id' => $branch->id,
            ]);
        }
        $this->assertSame($ownerBefore, $owner->fresh()->getRawOriginal());
        foreach (['clinic.legal_entity_registered', 'subscription_plan_price.created', 'clinic_subscription.assigned', 'branch.activated', 'clinic.activated'] as $action) {
            $event = AuditLog::query()->where('action', $action)->sole();
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    public function test_non_platform_and_inactive_owners_are_rejected(): void
    {
        foreach ([['scope' => 'clinic'], ['is_active' => false]] as $attributes) {
            $owner = User::factory()->create($attributes);
            config(['role-permissions.owner_user_id' => $owner->id]);
            $this->assertRefused(PlatformAdminSeeder::class, 'existing active platform owner');
        }
        $this->assertDatabaseMissing('users', ['username' => 'platform_admin']);
    }

    public function test_signed_audit_failure_rolls_back_creation_membership_and_role(): void
    {
        $auditCount = AuditLog::query()->count();
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER reject_seed_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'branch.role_assigned'
            BEGIN SELECT RAISE(ABORT, 'Test audit failure'); END
            SQL);

        try {
            $this->seed(ClinicAdminSeeder::class);
            $this->fail('Expected the signed audit write to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Test audit failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('user_branch_memberships', 0);
        $this->assertDatabaseCount('user_branch_roles', 0);
        $this->assertDatabaseCount('audit_logs', $auditCount);
    }

    public function test_production_refuses_every_administrator_seeder(): void
    {
        $this->app->instance('env', 'production');
        foreach ([PlatformAdminSeeder::class, ClinicAdminSeeder::class, ClinicSubAdminSeeder::class] as $seeder) {
            $this->assertRefused($seeder, 'only run in local or testing');
        }
        $this->assertDatabaseCount('users', 1);
    }

    public function test_platform_bootstrap_requires_the_existing_account_management_permission(): void
    {
        config(['accounts.maintainer_ids' => []]);
        $this->expectException(AuthorizationException::class);
        $this->seed(PlatformAdminSeeder::class);
    }

    private function account(string $username): User
    {
        return User::query()->where('username', $username)->sole();
    }

    private function assertRefused(string $seeder, string $message): void
    {
        try {
            Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
            $this->fail('Expected the administrator seeder to refuse execution.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function assertValidationRejected(callable $action, string $field): void
    {
        try {
            $action();
            $this->fail("Expected validation to reject $field.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }
}

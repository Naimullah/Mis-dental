<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Database\Seeders\Access\ClinicUsersSeeder;
use Database\Seeders\Access\DemoRoleUsersSeeder;
use Database\Seeders\Clinics\ClinicStructureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoRoleUsersSeederTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Shared-Demo-Password1!';

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        config([
            'audit.key' => 'demo-seeder-test-key',
            'role-permissions.owner_user_id' => $owner->id,
            'accounts.maintainer_ids' => [(string) $owner->id],
            'admin-seeders.demo_users_password' => self::PASSWORD,
        ]);
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->seed(ClinicStructureSeeder::class);
    }

    public function test_clinic_users_cover_the_catalog_and_preserve_credentials_on_repeat(): void
    {
        config([
            'admin-seeders.clinic_code' => 'DEMO-KABUL',
            'admin-seeders.branch_code' => 'MAIN',
            'admin-seeders.clinic_admin.username' => 'clinic_admin',
            'admin-seeders.clinic_admin.email' => 'clinic.admin@example.test',
            'admin-seeders.clinic_admin.password' => self::PASSWORD,
            'admin-seeders.clinic_sub_admin.email' => 'clinic.subadmin@example.test',
            'admin-seeders.clinic_sub_admin.password' => self::PASSWORD,
        ]);
        $plan = DB::table('subscription_plans')->insertGetId(['code' => 'ACCESS', 'name' => 'Access test']);
        DB::table('subscription_plans')->where('id', $plan)->update(['status' => 'active']);
        DB::table('clinic_subscriptions')->insert([
            'clinic_id' => DB::table('clinics')->where('code', 'DEMO-KABUL')->value('id'),
            'plan_id' => $plan,
            'starts_at' => now()->utc()->subDay()->toDateTimeString(),
            'expires_at' => now()->utc()->addDay()->toDateTimeString(),
            'grace_until' => now()->utc()->addDays(2)->toDateTimeString(),
        ]);
        $catalog = config('permissions.definitions');
        $this->seed(ClinicUsersSeeder::class);
        $this->assertSame($catalog, config('permissions.definitions'));
        $this->assertDatabaseCount('users', 9);
        $this->assertDatabaseCount('user_branch_roles', 8);
        $clinicTables = [
            'clinics', 'clinic_branches', 'clinic_settings', 'clinic_legal_entities',
            'legal_entity_tax_registrations', 'clinic_addresses', 'clinic_contacts', 'clinic_licenses',
            'clinic_translations', 'branch_closures', 'branch_addresses', 'branch_contacts',
            'branch_licenses', 'branch_working_hours', 'branch_translations', 'branch_settings',
            'clinic_supported_locales', 'branch_supported_locales', 'clinic_ui_translation_overrides',
            'clinic_subscriptions', 'user_branch_memberships', 'user_branch_roles',
            'roles', 'permissions', 'role_permissions',
        ];
        $counts = [];
        foreach ($clinicTables as $table) {
            $counts[$table] = DB::table($table)->count();
            $this->assertGreaterThan(0, $counts[$table], "Expected seeded records in [{$table}].");
        }
        $this->seed(ClinicStructureSeeder::class);
        $logs = AuditLog::where('action', 'clinic.tax_registration_created')->get();
        $this->assertCount($counts['legal_entity_tax_registrations'], $logs);
        foreach ($logs as $log) {
            $this->assertSame('console', $log->source);
            $this->assertSame('clinic', $log->scope);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertDatabaseHas('legal_entity_tax_registrations', ['id' => $log->entity_id, 'clinic_id' => $log->clinic_id]);
        }
        foreach ($clinicTables as $table) {
            $this->assertSame($counts[$table], DB::table($table)->count(), "Expected idempotent seeding for [{$table}].");
        }
        $passwords = DB::table('users')->orderBy('id')->pluck('password')->all();
        $grants = DB::table('role_permissions')->count();
        config(['admin-seeders.demo_users_password' => 'Changed-Demo-Password2!']);
        $this->seed(ClinicUsersSeeder::class);
        $this->assertSame($passwords, DB::table('users')->orderBy('id')->pluck('password')->all());
        $this->assertDatabaseCount('role_permissions', $grants);
        $this->assertDatabaseCount('user_branch_roles', 8);
        $clinicRoles = collect(config('roles.definitions'))->where('scope', 'clinic')->pluck('code');
        foreach (config('role-permission-matrix') as $role => $codes) {
            $actual = DB::table('role_permissions as rp')->join('permissions as p', 'rp.permission_id', '=', 'p.id')
                ->join('roles as r', 'rp.role_id', '=', 'r.id')->where('r.code', $role)->pluck('p.code')->all();
            if (! $clinicRoles->containsStrict($role)) {
                $this->assertSame([], $actual, "Clinic seeding must not grant access to {$role}.");

                continue;
            }
            $expected = $role === 'clinic_admin' ? collect($catalog)->pluck('code')
                ->filter(fn ($code) => str_starts_with($code, 'clinic.'))->values()->all() : $codes;
            $this->assertEqualsCanonicalizing($expected, $actual);
        }
    }

    public function test_failed_account_setup_rolls_back_grants_and_restores_configuration(): void
    {
        $matrix = config('role-permission-matrix');
        config(['admin-seeders.clinic_code' => 'MISSING']);
        try {
            $this->seed(ClinicUsersSeeder::class);
            $this->fail('Missing clinic should abort provisioning.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('MISSING', $exception->getMessage());
        }
        $this->assertSame($matrix, config('role-permission-matrix'));
        $this->assertDatabaseCount('role_permissions', 0);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_clinic_structure_seeder_refuses_production_environment(): void
    {
        app()->detectEnvironment(fn () => 'production');

        try {
            app(ClinicStructureSeeder::class)->run();
            $this->fail('Clinic demo data must not be seeded in production.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('local or testing', $exception->getMessage());
        }
    }

    public function test_herat_admin_uses_shared_demo_password_on_create_and_reseed(): void
    {
        $this->seed(DemoRoleUsersSeeder::class);

        $heratAdmin = User::query()->where('email', 'herat.admin@example.test')->sole();
        $this->assertSame('herat_admin', $heratAdmin->username);
        $this->assertTrue(Hash::check(self::PASSWORD, $heratAdmin->password));
        $this->assertDatabaseHas('user_branch_roles', [
            'membership_id' => DB::table('user_branch_memberships')->where('user_id', $heratAdmin->id)->value('id'),
            'role_id' => DB::table('roles')->where(['code' => 'clinic_admin', 'scope' => 'clinic'])->value('id'),
        ]);

        $heratAdmin->forceFill([
            'password' => 'Different-Password2!',
            'password_change_required' => true,
        ])->saveOrFail();
        $this->seed(DemoRoleUsersSeeder::class);

        $this->assertTrue(Hash::check(self::PASSWORD, $heratAdmin->fresh()->password));
        $this->assertFalse($heratAdmin->fresh()->password_change_required);
        $this->assertDatabaseCount('users', 7);
    }
}

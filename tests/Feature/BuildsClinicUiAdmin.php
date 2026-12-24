<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Support\Facades\DB;

trait BuildsClinicUiAdmin
{
    private function clinicUiAdmin(): User
    {
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->ensureClinic(50);
        DB::table('countries')->insertOrIgnore([
            'iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true,
        ]);
        DB::table('currencies')->insertOrIgnore([
            'code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true,
        ]);
        DB::table('clinics')->where('id', 50)->update(['status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 50, 'country_code' => 'AF', 'legal_name' => 'Test Clinic Ltd',
            'registration_number' => 'TEST-50', 'registration_status' => 'registered',
            'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main', 'status' => 'active',
            'time_zone' => 'Asia/Kabul', 'is_main_branch' => true, 'country_iso2' => 'AF',
            'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]);
        $platformActor = User::factory()->create(['scope' => 'platform']);
        $admin = User::factory()->create(['scope' => 'clinic']);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $admin->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s'), 'is_primary' => true,
        ]);
        $adminRole = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membership, 'role_id' => $adminRole, 'assigned_by' => $platformActor->id, 'assigned_at' => now(),
        ]);
        foreach ([
            Permission::VIEW_CLINIC_UI_TRANSLATIONS_SCOPED,
            Permission::CREATE_CLINIC_UI_TRANSLATIONS_SCOPED,
            Permission::UPDATE_CLINIC_UI_TRANSLATIONS_SCOPED,
            Permission::REVIEW_CLINIC_UI_TRANSLATIONS_SCOPED,
            Permission::DELETE_CLINIC_UI_TRANSLATIONS_SCOPED,
            Permission::RESTORE_CLINIC_UI_TRANSLATIONS_SCOPED,
        ] as $permission) {
            DB::table('role_permissions')->insert([
                'role_id' => $adminRole,
                'permission_id' => DB::table('permissions')->where('code', $permission)->value('id'),
            ]);
        }

        return $admin;
    }
}

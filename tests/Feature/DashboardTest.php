<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    public function test_branch_counters_follow_current_permissions_and_membership(): void
    {
        $this->withoutVite();
        $admin = $this->clinicUiAdmin();
        $role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        $branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        foreach ([Permission::VIEW_CLINIC_DASHBOARD, Permission::VIEW_CLINIC_BRANCH_DASHBOARD, Permission::VIEW_APPOINTMENTS] as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role,
                'permission_id' => Permission::where('code', $code)->value('id')]);
        }
        $this->actingAs($admin)->get('/clinic/50/dashboard')->assertInertia(fn ($page) => $page->has('overview', 1)
            ->where('overview.0.today', 0)->where('overview.0.zone', 'Asia/Kabul')->where('overview.0.overdue', 0));
        DB::table('role_permissions')->where(['role_id' => $role,
            'permission_id' => Permission::where('code', Permission::VIEW_APPOINTMENTS)->value('id')])->delete();
        $this->get("/clinic/50/branches/$branch/dashboard")->assertInertia(fn ($page) => $page->missing('overview.0.today')->missing('overview.0.appointments'));
        DB::table('user_branch_roles')->where('role_id', $role)->delete();
        $this->getJson("/clinic/50/branches/$branch/dashboard")->assertForbidden();
    }

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }
}

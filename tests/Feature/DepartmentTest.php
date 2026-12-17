<?php

namespace Tests\Feature;

use App\Models\Departments\Department;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DepartmentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/departments';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_lifecycle_is_audited_listed_and_filtered(): void
    {
        $this->actingAs($this->owner)->post(self::URL, ['name' => '  Orthodontics  '])->assertSessionHasNoErrors();
        $id = Department::query()->sole()->id;
        $this->assertDatabaseHas('departments', ['id' => $id, 'clinic_id' => 50, 'name' => 'Orthodontics', 'is_active' => true]);
        $this->post(self::URL, ['name' => 'ارتودانسی'])->assertSessionHasNoErrors();

        $this->put(self::URL."/{$id}", ['name' => 'Orthodontic care'])->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->get(self::URL.'?state=inactive&q=ortho')->assertInertia(fn (Assert $page) => $page
            ->has('departments.data', 1)->where('departments.data.0.name', 'Orthodontic care'));
        $this->get(self::URL.'?state=active')->assertInertia(fn (Assert $page) => $page->has('departments.data', 1));
        $this->getJson(self::URL.'?sort=clinic_id')->assertUnprocessable();
        $this->patch(self::URL."/{$id}/status", ['is_active' => true])->assertSessionHasNoErrors();
        $this->delete(self::URL."/{$id}")->assertMethodNotAllowed();

        foreach (['created' => 2, 'renamed' => 1, 'deactivated' => 1, 'reactivated' => 1] as $event => $count) {
            $this->assertSame($count, DB::table('audit_logs')->where('action', 'clinic.department_'.$event)->count(), $event);
        }
    }

    public function test_names_clinic_scope_and_closed_clinics(): void
    {
        $this->actingAs($this->owner)->post(self::URL, ['name' => 'Surgery'])->assertSessionHasNoErrors();
        $id = Department::query()->sole()->id;
        $other = str_replace('/50/', '/51/', self::URL);

        $this->post(self::URL, ['name' => 'SURGERY'])->assertSessionHasErrors('name');
        $this->post(self::URL, ['name' => 'Ärzte'])->assertSessionHasNoErrors();
        $this->post(self::URL, ['name' => 'ÄRZTE'])->assertSessionHasErrors('name');
        $this->post(self::URL, ['name' => '   '])->assertSessionHasErrors('name');
        $this->post(self::URL, ['name' => str_repeat('a', 121)])->assertSessionHasErrors('name');
        $this->post(self::URL, ['name' => 'Lab', 'clinic_id' => 51])->assertSessionHasErrors('clinic_id');
        $this->post($other, ['name' => 'Surgery'])->assertSessionHasNoErrors();
        $this->put($other."/{$id}", ['name' => 'Moved'])->assertNotFound();

        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->post(self::URL, ['name' => 'Lab'])->assertSessionHasErrors('name');
        $this->patch(self::URL."/{$id}/status", ['is_active' => false])->assertSessionHasErrors('name');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    }

    public function test_view_and_manage_permissions(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'dept_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($viewer)->get(self::URL)->assertForbidden();
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_DEPARTMENTS)->value('id')]);
        request()->attributes->replace([]);

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(self::URL, ['name' => 'Lab'])->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
    }

    public function test_sidebar_page_lists_and_searches_every_clinic(): void
    {
        DB::table('departments')->insert([['clinic_id' => 50, 'name' => 'Surgery'], ['clinic_id' => 51, 'name' => 'Lab']]);
        $url = '/platform/tenants/departments';

        $this->actingAs($this->owner)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('clinic', null)->where('canManage', false)->has('departments.data', 2)->has('clinicOptions', 2));
        $this->get($url.'?q=clinic+51')->assertInertia(fn (Assert $page) => $page
            ->has('departments.data', 1)->where('departments.data.0.name', 'Lab'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    }

    public function test_database_guards_names_ownership_and_history(): void
    {
        $row = ['clinic_id' => 50, 'name' => 'Surgery'];
        $id = DB::table('departments')->insertGetId($row);

        foreach ([
            fn () => DB::table('departments')->insert(['clinic_id' => 50, 'name' => 'surgery']),
            fn () => DB::table('departments')->insert(['clinic_id' => 999, 'name' => 'Lab']),
            fn () => DB::table('departments')->insert(['clinic_id' => 50, 'name' => ' ']),
            fn () => DB::table('departments')->where('id', $id)->update(['clinic_id' => 51]),
            fn () => DB::table('departments')->where('id', $id)->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid department write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('departments', 1);
            }
        }
    }
}

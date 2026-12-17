<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PositionTest extends TestCase
{
    use RefreshDatabase;

    private int $department;

    private int $otherDepartment;

    private string $url;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->department = DB::table('departments')->insertGetId(['clinic_id' => 50, 'name' => 'Operations']);
        $this->otherDepartment = DB::table('departments')->insertGetId(['clinic_id' => 51, 'name' => 'Other operations']);
        $this->url = "/platform/tenants/clinics/50/departments/{$this->department}/positions";
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_lifecycle_audit_and_department_guard(): void
    {
        $this->actingAs($this->owner)->post($this->url, ['title' => '  Clinic Coordinator  '])->assertSessionHasNoErrors();
        $id = DB::table('positions')->value('id');
        $this->post($this->url, ['title' => 'clinic coordinator'])->assertSessionHasErrors('title');
        $this->put($this->url.'/'.$id, ['title' => 'Operations lead', 'department_id' => $this->otherDepartment])->assertSessionHasErrors('department_id');
        $this->put($this->url.'/'.$id, ['title' => 'Operations lead'])->assertSessionHasNoErrors();
        $parentStatus = "/platform/tenants/clinics/50/departments/{$this->department}/status";
        $this->patch($parentStatus, ['is_active' => false])->assertSessionHasErrors('is_active');
        $this->get($this->url.'?q=lead&state=active&sort=title')->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/departments/positions/index')
            ->has('positions.data', 1)->where('positions.data.0.title', 'Operations lead'));
        $this->patch($this->url.'/'.$id.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->patch($parentStatus, ['is_active' => false])->assertSessionHasNoErrors();
        $this->post($this->url, ['title' => 'Another position'])->assertSessionHasErrors('title');
        $this->patch($this->url.'/'.$id.'/status', ['is_active' => true])->assertSessionHasErrors('is_active');
        $this->patch($parentStatus, ['is_active' => true])->assertSessionHasNoErrors();
        $this->patch($this->url.'/'.$id.'/status', ['is_active' => true])->assertSessionHasNoErrors();
        foreach (['created', 'renamed', 'deactivated', 'reactivated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.position_'.$event, 'clinic_id' => 50]);
        }
    }

    public function test_platform_permissions_and_ownership_are_enforced(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($clinicUser)->get($this->url)->assertForbidden();
        $reader = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'position_reader', 'name' => 'Position reader', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert([
            'role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_POSITIONS)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $reader->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($reader)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post($this->url, ['title' => 'Forbidden'])->assertForbidden();
        $this->actingAs($this->owner)->get(str_replace('/clinics/50/', '/clinics/51/', $this->url))->assertNotFound();
        $other = DB::table('positions')->insertGetId(['clinic_id' => 51, 'department_id' => $this->otherDepartment, 'title' => 'Other']);
        $this->put($this->url.'/'.$other, ['title' => 'Forbidden'])->assertNotFound();
    }

    public function test_database_blocks_invalid_position_changes(): void
    {
        $table = DB::table('positions');
        $row = ['clinic_id' => 50, 'department_id' => $this->department, 'title' => 'Lead'];
        $id = $table->insertGetId($row);
        foreach ([
            fn () => $table->insert([...$row, 'department_id' => $this->otherDepartment]),
            fn () => $table->insert([...$row, 'title' => 'lead']),
            fn () => (clone $table)->where('id', $id)->update(['clinic_id' => 51, 'department_id' => $this->otherDepartment]),
            fn () => (clone $table)->where('id', $id)->delete(),
            fn () => DB::table('departments')->where('id', $this->department)->update(['is_active' => false]),
        ] as $operation) {
            $this->rejects($operation);
        }
        (clone $table)->where('id', $id)->update(['is_active' => false]);
        DB::table('departments')->where('id', $this->department)->update(['is_active' => false]);
        $this->rejects(fn () => (clone $table)->where('id', $id)->update(['is_active' => true]));
    }

    private function rejects(callable $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('The database accepted an invalid position change.');
        } catch (QueryException) {
            $this->assertDatabaseCount('positions', 1);
        }
    }
}

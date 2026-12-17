<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Teeth\Tooth;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

class ToothCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/teeth';

    public function test_catalog_seeds_both_dentitions(): void
    {
        $this->assertSame(32, Tooth::where('dentition_type', 'permanent')->count());
        $this->assertSame(20, Tooth::where('dentition_type', 'primary')->count());
        $this->assertDatabaseHas('teeth', ['tooth_code' => '55', 'tooth_name' => 'Upper right second molar']);
    }

    public function test_database_guards_tooth_identity_and_validity(): void
    {
        $tooth = Tooth::where('tooth_code', '11')->firstOrFail();

        foreach ([
            fn () => DB::table('teeth')->where('id', $tooth->id)->update(['id' => 1000]),
            fn () => DB::table('teeth')->where('id', $tooth->id)->update(['tooth_code' => '51', 'dentition_type' => 'primary']),
            fn () => DB::table('teeth')->insert(['tooth_code' => '11', 'dentition_type' => 'primary', 'tooth_name' => 'Invalid']),
            fn () => DB::table('teeth')->insert(['tooth_code' => '56', 'dentition_type' => 'primary', 'tooth_name' => 'Invalid']),
            fn () => DB::table('teeth')->insert(['tooth_code' => '11', 'dentition_type' => 'permanent', 'tooth_name' => 'Duplicate']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertDatabaseHas('teeth', ['id' => $tooth->id, 'tooth_code' => '11']);
            }
        }
    }

    public function test_teeth_cannot_be_deleted_by_the_database_or_the_model(): void
    {
        $count = Tooth::count();
        $tooth = Tooth::where('tooth_code', '11')->firstOrFail();

        // Foreign keys alone would also stop this delete, so check the trigger itself exists.
        $this->assertSame(1, DB::table('sqlite_master')->where('type', 'trigger')->where('name', 'teeth_no_delete')->count());

        try {
            DB::table('teeth')->where('id', $tooth->id)->delete();
            $this->fail('The database accepted deleting a tooth.');
        } catch (QueryException) {
            $this->assertSame($count, Tooth::count());
        }

        try {
            $tooth->delete();
            $this->fail('The model accepted deleting a tooth.');
        } catch (LogicException) {
            $this->assertSame($count, Tooth::count());
        }

        $tooth->tooth_name = 'Renamed';
        try {
            $tooth->save();
            $this->fail('The model accepted saving a tooth.');
        } catch (LogicException) {
            $this->assertSame('Upper right central incisor', Tooth::findOrFail($tooth->id)->tooth_name);
        }
    }

    public function test_listing_is_read_only_permission_gated_and_paginated(): void
    {
        $this->withoutVite();
        $this->get(self::URL)->assertRedirect(route('login'));

        $user = User::factory()->create();
        $this->actingAs($user)->get(self::URL)->assertForbidden();
        config(['role-permissions.owner_user_id' => $user->id]);

        $this->get(self::URL.'?dentition=primary&sort=tooth_code&direction=desc&per_page=10&page=2')
            ->assertInertia(fn (Assert $page) => $page
                ->component('platform/master-data/teeth/index')
                ->has('teeth.data', 10)
                ->where('teeth.data.0.tooth_code', '65')
                ->where('teeth.total', 20)
                ->where('can.viewTeeth', true));

        $this->get(self::URL.'?q=UPPER%20RIGHT%20SECOND%20MOLAR&dentition=primary')
            ->assertInertia(fn (Assert $page) => $page
                ->has('teeth.data', 1)
                ->where('teeth.data.0.tooth_code', '55'));
        $this->getJson(self::URL.'?sort=id')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->post(self::URL)->assertMethodNotAllowed();
    }

    public function test_permission_can_be_granted_to_a_platform_role(): void
    {
        $this->withoutVite();
        app(PermissionCatalog::class)->sync(apply: true);
        $user = User::factory()->create();
        $roleId = DB::table('roles')->insertGetId([
            'clinic_id' => null,
            'code' => 'teeth_reader',
            'name' => 'Teeth reader',
            'scope' => 'platform',
            'is_system' => false,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => Permission::where('code', Permission::VIEW_TEETH)->sole()->id,
        ]);
        DB::table('user_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'assigned_by' => null,
            'assigned_at' => now(),
        ]);

        $this->actingAs($user)->get(self::URL)->assertOk();
        $user->forceFill(['is_active' => false])->save();
        $this->get(self::URL)->assertForbidden();
    }
}

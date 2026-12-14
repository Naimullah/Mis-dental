<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\ToothNumberingSystem;
use App\Models\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Teeth\ToothNumberingSystemService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** S03.03 tooth numbering systems: rename, switch on or off, audit and access. */
class ToothNumberingManagementTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/tooth-numbering-systems';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_rename_validates_trims_and_audits_only_real_changes(): void
    {
        $this->service()->rename($this->owner, 'universal', '  Universal numbering  ');
        $this->assertSame('Universal numbering', ToothNumberingSystem::findOrFail('universal')->name);
        $this->assertSame(1, $this->audits('tooth_numbering_system.updated', 'universal'));

        $this->service()->rename($this->owner, 'universal', 'Universal numbering');
        $this->assertSame(1, $this->audits('tooth_numbering_system.updated', 'universal'), 'no change, no audit entry');

        foreach (['', '   ', str_repeat('n', 121), "Bad\u{202E}name", ['array']] as $bad) {
            try {
                $this->service()->rename($this->owner, 'universal', $bad);
                $this->fail('Accepted an invalid name.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('name', $exception->errors());
            }
        }
        $this->assertSame('Universal numbering', ToothNumberingSystem::findOrFail('universal')->name);
    }

    public function test_switching_on_and_off_is_audited_and_fdi_stays_on(): void
    {
        $this->service()->setActive($this->owner, 'universal', false);
        $this->assertFalse(ToothNumberingSystem::findOrFail('universal')->is_active);
        $this->service()->setActive($this->owner, 'universal', false);
        $this->service()->setActive($this->owner, 'universal', true);
        $this->assertTrue(ToothNumberingSystem::findOrFail('universal')->is_active);
        $this->assertSame(1, $this->audits('tooth_numbering_system.deactivated', 'universal'));
        $this->assertSame(1, $this->audits('tooth_numbering_system.activated', 'universal'));

        foreach ([['fdi', false], ['universal', 'maybe']] as [$code, $value]) {
            try {
                $this->service()->setActive($this->owner, $code, $value);
                $this->fail('Accepted an invalid change.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('is_active', $exception->errors());
            }
        }
        $this->assertTrue(ToothNumberingSystem::findOrFail('fdi')->is_active);

        // A system without a complete mapping cannot be switched on.
        DB::table('tooth_numbering_systems')->insert(['code' => 'unmapped', 'name' => 'Unmapped', 'is_active' => false]);
        try {
            $this->service()->setActive($this->owner, 'unmapped', true);
            $this->fail('Switched on an unmapped system.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('is_active', $exception->errors());
        }
        $this->assertSame(0, $this->audits('tooth_numbering_system.activated', 'unmapped'));
    }

    public function test_unknown_systems_are_404_and_clinic_users_are_refused(): void
    {
        try {
            $this->service()->rename($this->owner, 'unknown', 'Unknown');
            $this->fail('Renamed a missing system.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        foreach ([User::factory()->create(['scope' => 'clinic']), User::factory()->create(['is_active' => false])] as $actor) {
            try {
                $this->service()->setActive($actor, 'universal', false);
                $this->fail('Changed by a clinic or inactive user.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertTrue(ToothNumberingSystem::findOrFail('universal')->is_active);
    }

    public function test_screen_access_and_writes(): void
    {
        $this->get(self::URL)->assertRedirect('/login');
        $plain = User::factory()->create();
        $this->actingAs($plain)->get(self::URL)->assertForbidden();
        $this->actingAs($plain)->put(self::URL.'/universal', ['name' => 'X'])->assertForbidden();

        $this->actingAs($this->owner)->get(self::URL)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('platform/master-data/tooth-numbering-systems/index')
                ->has('systems', 3)
                ->where('systems.0.code', 'fdi')
                ->where('systems.0.is_default', true)
                ->where('systems.1.has_mapping', true)
                ->where('systems.1.code', 'palmer')
                ->where('systems.1.is_active', false)
                ->where('canManage', true));

        $this->from(self::URL);
        $this->put(self::URL.'/universal', ['name' => ''])->assertSessionHasErrors('name');
        $this->put(self::URL.'/universal', ['name' => 'Universal (ADA)'])->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->patch(self::URL.'/fdi/status', ['is_active' => false])->assertSessionHasErrors('is_active');
        $this->patch(self::URL.'/universal/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse(ToothNumberingSystem::findOrFail('universal')->is_active);
        $this->put(self::URL.'/unknown', ['name' => 'Unknown'])->assertNotFound();
        $this->post(self::URL, ['code' => 'palmer', 'name' => 'Palmer'])->assertStatus(405);
        $this->delete(self::URL.'/universal')->assertStatus(405);
    }

    public function test_view_and_manage_are_separate_role_permissions(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $roleId = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'numbering_reader', 'name' => 'Numbering reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => (int) DB::table('permissions')->where('code', Permission::VIEW_TOOTH_NUMBERING)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => now()]);

        $this->actingAs($user)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->actingAs($user)->put(self::URL.'/universal', ['name' => 'X'])->assertForbidden();
        $this->actingAs($user)->patch(self::URL.'/universal/status', ['is_active' => false])->assertForbidden();

        DB::table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => (int) DB::table('permissions')->where('code', Permission::MANAGE_TOOTH_NUMBERING)->value('id'),
        ]);
        $this->actingAs($user)->put(self::URL.'/universal', ['name' => 'Universal numbering'])->assertSessionHasNoErrors();
        $this->assertSame('Universal numbering', ToothNumberingSystem::findOrFail('universal')->name);
    }

    public function test_a_system_used_as_a_clinic_default_cannot_be_turned_off(): void
    {
        $this->ensureClinic(1);
        DB::table('clinic_settings')->updateOrInsert(
            ['clinic_id' => 1],
            ['default_dental_numbering_code' => 'universal', 'created_at' => now(), 'updated_at' => now()],
        );

        try {
            $this->service()->setActive($this->owner, 'universal', false);
            $this->fail('Turned off a system that a clinic uses as its default.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('is_active', $exception->errors());
        }
        $this->assertTrue(ToothNumberingSystem::findOrFail('universal')->is_active);

        DB::table('clinic_settings')->where('clinic_id', 1)->update(['default_dental_numbering_code' => 'fdi']);
        $this->service()->setActive($this->owner, 'universal', false);
        $this->assertFalse(ToothNumberingSystem::findOrFail('universal')->is_active);
    }

    private function service(): ToothNumberingSystemService
    {
        return app(ToothNumberingSystemService::class);
    }

    private function audits(string $action, string $code): int
    {
        return DB::table('audit_logs')->where('action', $action)->where('entity_type', 'tooth_numbering_system')->where('entity_id', $code)->count();
    }
}

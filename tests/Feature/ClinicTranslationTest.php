<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('locales')->insert([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        Clinic::findOrFail(50)->update(['default_locale_code' => 'fa-AF']);
    }

    public function test_fallback_uses_one_enabled_translation_and_audits_changes(): void
    {
        $owner = User::factory()->create();
        $dari = self::URL.'/50/translations/fa-AF';
        $pashto = self::URL.'/50/translations/ps-AF';
        $values = ['display_name' => 'نام کلینیک', 'public_description' => "توضیح\r\nخط دوم"];
        $this->put($dari, $values)->assertRedirect(route('login'));
        $this->actingAs($owner)->put($dari, $values)->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->from(self::URL)->withSession(['locale' => 'ps-AF']);

        $this->putJson($dari, [...$values, 'clinic_id' => 51])->assertUnprocessable()->assertJsonValidationErrors('clinic_id');
        $this->putJson($dari, [...$values, 'public_description' => "Unsafe\u{202E}"])
            ->assertUnprocessable()->assertJsonValidationErrors('public_description');
        $this->put($dari, $values)->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->get(self::URL.'?q='.rawurlencode('نام کلینیک'))->assertInertia(fn (Assert $page) => $page
            ->has('clinics.data', 1)
            ->where('clinics.data.0.localized_name', 'نام کلینیک')
            ->where('clinics.data.0.public_description', "توضیح\nخط دوم"));

        $this->put($pashto, ['display_name' => 'د کلینیک نوم'])->assertSessionHasNoErrors();
        $this->get(self::URL.'?q=TEST-50')->assertInertia(fn (Assert $page) => $page
            ->where('clinics.data.0.localized_name', 'د کلینیک نوم')
            ->where('clinics.data.0.public_description', null));
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => false]);
        $this->putJson($pashto, ['display_name' => 'Unavailable'])->assertUnprocessable()->assertJsonValidationErrors('locale_code');
        $this->get(self::URL.'?q=TEST-50')->assertInertia(fn (Assert $page) => $page
            ->where('clinics.data.0.localized_name', 'نام کلینیک'));

        $this->put($dari, ['display_name' => 'نام تازه'])->assertSessionHasNoErrors();
        $this->put($dari, ['display_name' => 'نام تازه'])->assertSessionHasNoErrors();
        $this->delete($dari)->assertSessionHasNoErrors();
        $this->delete($dari)->assertSessionHasNoErrors();
        $this->get(self::URL.'?q=TEST-50')->assertInertia(fn (Assert $page) => $page
            ->where('clinics.data.0.localized_name', 'Test clinic 50')
            ->where('clinics.data.0.public_description', null));
        $this->assertDatabaseMissing('clinic_translations', ['clinic_id' => 51]);
        foreach (['created', 'updated', 'removed'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')->where([
                'action' => 'clinic.translation_'.$action, 'entity_id' => '50:fa-AF',
                'clinic_id' => 50, 'actor_id' => $owner->id,
            ])->count());
        }
    }

    public function test_viewers_cannot_edit_or_read_the_full_translation_set(): void
    {
        app(PermissionCatalog::class)->sync(apply: true);
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'clinic_reader', 'name' => 'Clinic reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_by' => null, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert([
            'role_id' => $role, 'permission_id' => Permission::where('code', Permission::VIEW_CLINICS)->sole()->id,
        ]);
        DB::table('clinic_translations')->insert(['clinic_id' => 50, 'locale_code' => 'fa-AF', 'display_name' => 'Localized']);
        $this->actingAs($user)->get(self::URL.'?q=TEST-50')->assertInertia(fn (Assert $page) => $page
            ->where('canTranslate', false)->where('clinics.data.0.localized_name', 'Localized')->missing('clinics.data.0.translations'));
        $this->put(self::URL.'/50/translations/fa-AF', ['display_name' => 'Changed'])->assertForbidden();
    }

    public function test_database_requires_one_valid_translation_per_clinic_and_locale(): void
    {
        $table = DB::table('clinic_translations');
        $row = ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'display_name' => 'Localized'];
        $table->insert($row);
        foreach ([
            $row,
            [...$row, 'clinic_id' => 99999],
            [...$row, 'locale_code' => 'xx'],
            [...$row, 'locale_code' => 'ps-AF', 'display_name' => ' '],
            [...$row, 'locale_code' => 'ps-AF', 'public_description' => str_repeat('x', 4001)],
        ] as $invalid) {
            try {
                DB::transaction(fn () => $table->insert($invalid));
                $this->fail('Expected the database to reject a translation.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_translations', 1);
            }
        }
    }

    public function test_database_refuses_to_move_a_translation(): void
    {
        $this->ensureClinic(51);
        $row = ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'display_name' => 'Localized'];
        DB::table('clinic_translations')->insert($row);

        foreach ([['clinic_id' => 51], ['locale_code' => 'ps-AF']] as $move) {
            try {
                DB::transaction(fn () => DB::table('clinic_translations')->update($move));
                $this->fail('Expected the database to refuse moving a translation.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('A translation cannot move', $exception->getMessage());
            }
        }
        DB::table('clinic_translations')->update(['display_name' => 'Renamed']);

        $this->assertDatabaseHas('clinic_translations', [...$row, 'display_name' => 'Renamed']);
        $this->assertDatabaseCount('clinic_translations', 1);
    }
}

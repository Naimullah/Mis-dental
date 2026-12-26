<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicContact;
use App\Models\ClinicServices\ClinicService;
use App\Models\ClinicServices\ClinicServicePrice;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Services\Service;
use App\Models\Users\User;
use App\Services\Clinics\ClinicContactService;
use App\Services\Clinics\ClinicTranslations;
use App\Services\Permissions\CustomPermissions;
use App\Services\ServiceCatalog\ClinicServicePrices;
use App\Services\ServiceCatalog\ServiceTranslations;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class SoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->ensureClinic(50);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id,
            'permissions.definition_maintainer_ids' => [(string) $this->owner->id]]);
        DB::table('locales')->updateOrInsert(['code' => 'fa-AF'],
            ['english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
    }

    public function test_a_removed_translation_is_kept_hidden_and_restored(): void
    {
        $service = Service::factory()->create();
        $clinic = Clinic::query()->findOrFail(50);
        $locale = Locale::query()->findOrFail('fa-AF');
        $services = app(ServiceTranslations::class);
        $clinics = app(ClinicTranslations::class);

        $services->save($this->owner, $service, $locale, 'First', 'Text');
        $services->remove($this->owner, $service, $locale);
        $clinics->save($this->owner, $clinic, $locale, ['display_name' => 'Clinic']);
        $clinics->remove($this->owner, $clinic, $locale);

        $this->assertSame(0, $service->translations()->count());
        $this->assertSame(0, $clinic->translations()->count());
        $this->assertNotNull(DB::table('service_translations')->value('deleted_at'));
        $this->assertNotNull(DB::table('clinic_translations')->value('deleted_at'));

        $services->save($this->owner, $service, $locale, 'Second', null);
        $clinics->save($this->owner, $clinic, $locale, ['display_name' => 'Clinic']);

        $this->assertSame('Second', $service->translations()->sole()->display_name);
        $this->assertSame(1, $clinic->translations()->count());
        $this->assertDatabaseCount('service_translations', 1);
        $this->assertDatabaseCount('clinic_translations', 1);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'service.translation_created')->count());
    }

    public function test_a_removed_contact_is_kept_and_does_not_block_a_new_one(): void
    {
        $contacts = app(ClinicContactService::class);
        $clinic = Clinic::query()->findOrFail(50);
        $data = ['contact_type' => 'phone', 'contact_value' => '+93701234567', 'is_primary' => true];

        $contacts->save($this->owner, $clinic, null, $data);
        $first = ClinicContact::query()->sole();
        $contacts->remove($this->owner, $clinic, $first->id);
        $contacts->save($this->owner, $clinic, null, $data);

        $this->assertNotSame($first->id, ClinicContact::query()->sole()->id);
        $this->assertSame(2, ClinicContact::withTrashed()->count());
        $this->assertNotNull(ClinicContact::onlyTrashed()->sole()->deleted_at);
    }

    public function test_a_removed_price_frees_its_period_and_a_started_price_cannot_be_removed(): void
    {
        DB::table('currencies')->updateOrInsert(['code' => 'AFN'], ['english_name' => 'AFN', 'minor_units' => 2, 'is_active' => true]);
        $service = ClinicService::factory()->create(['clinic_id' => 50]);
        $clinic = Clinic::query()->findOrFail(50);
        $prices = app(ClinicServicePrices::class);
        $input = ['currency_code' => 'AFN', 'unit_price' => '10', 'effective_from' => now()->utc()->addDays(5)->toDateString(), 'effective_to' => null];

        $prices->create($this->owner, $clinic, $service->id, $input);
        $prices->remove($this->owner, $clinic, $service->id, ClinicServicePrice::query()->sole()->id);
        $prices->create($this->owner, $clinic, $service->id, $input);

        $this->assertSame(1, ClinicServicePrice::query()->count());
        $this->assertSame(2, ClinicServicePrice::withTrashed()->count());

        $started = ClinicServicePrice::factory()->create(['clinic_id' => 50, 'clinic_service_id' => $service->id,
            'currency_code' => 'AFN', 'effective_from' => now()->utc()->subDays(5)->toDateString(),
            'effective_to' => now()->utc()->addDay()->toDateString()]);
        $this->expectException(QueryException::class);
        $started->delete();
    }

    public function test_a_removed_custom_permission_returns_and_gains_no_references_meanwhile(): void
    {
        $permissions = app(CustomPermissions::class);
        $input = ['code' => 'custom.reports.view', 'description' => 'View reports.', 'sensitivity' => 'low'];
        $permissions->save($this->owner, new Permission, $input);
        $permission = Permission::query()->where('code', $input['code'])->sole();
        $permissions->remove($this->owner, $permission);

        $this->assertNull(Permission::query()->find($permission->id));
        $this->assertDatabaseHas('permissions', ['id' => $permission->id]);
        $role = Role::factory()->create();
        $this->assertRefused(fn () => DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]));

        $permissions->save($this->owner, new Permission, [...$input, 'description' => 'Again.']);

        $this->assertSame($permission->id, Permission::query()->where('code', $input['code'])->sole()->id);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]);
        $this->assertRefused(fn () => DB::table('permissions')->where('id', $permission->id)->update(['deleted_at' => now()]));
    }

    public function test_the_migration_reverses_without_losing_contacts_and_refuses_to_revive_removed_rows(): void
    {
        $migration = require database_path('migrations/core/2026_12_08_000000_add_soft_delete_to_removable_records.php');
        $contacts = app(ClinicContactService::class);
        $clinic = Clinic::query()->findOrFail(50);
        foreach (['+93700000001', '+93700000002'] as $number) {
            $contacts->save($this->owner, $clinic, null, ['contact_type' => 'phone', 'contact_value' => $number]);
        }
        $last = (int) ClinicContact::query()->max('id');
        DB::table('clinic_contacts')->where('id', $last)->delete();

        // Later migrations put triggers on the removal column, so they are rolled back first, as a real rollback would.
        $later = array_map(fn (string $name) => require database_path('migrations/reference-data/'.$name.'.php'), [
            '2026_12_22_233000_protect_identity_document_type_translations', '2026_12_22_200000_protect_administrative_area_translations',
        ]);
        foreach ($later as $newer) {
            $newer->down();
        }
        $migration->down();
        $migration->up();
        foreach (array_reverse($later) as $newer) {
            $newer->up();
        }

        $this->assertSame(['+93700000001'], ClinicContact::query()->pluck('normalized_value')->all());
        $contacts->save($this->owner, $clinic, null, ['contact_type' => 'phone', 'contact_value' => '+93700000003']);
        $this->assertGreaterThan($last, (int) ClinicContact::query()->max('id'), 'A used id is never handed out again.');

        $contacts->remove($this->owner, $clinic, (int) ClinicContact::query()->max('id'));
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    private function assertRefused(callable $write): void
    {
        try {
            DB::transaction($write);
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted the write.');
    }
}

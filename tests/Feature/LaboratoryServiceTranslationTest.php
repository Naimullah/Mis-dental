<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseItem;
use App\Models\Laboratory\LaboratoryService;
use App\Models\Laboratory\LaboratoryServiceTranslation;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Database\Seeders\Laboratory\DentalLaboratorySeeder;
use Database\Seeders\Laboratory\LaboratoryServiceSeeder;
use Database\Seeders\Laboratory\LaboratoryServiceTranslationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 154: names of laboratory services in the clinic's languages. */
final class LaboratoryServiceTranslationTest extends TestCase
{
    use BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    private const URL = '/clinic/50/laboratory-services';

    private User $actor;

    private DentalLaboratory $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->grant(Permission::VIEW_LABORATORY_SERVICES, Permission::CREATE_LABORATORY_SERVICES, Permission::UPDATE_LABORATORY_SERVICES,
            Permission::VIEW_LABORATORY_SERVICE_TRANSLATIONS, Permission::CREATE_LABORATORY_SERVICE_TRANSLATIONS, Permission::UPDATE_LABORATORY_SERVICE_TRANSLATIONS);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'AFN', 'minor_units' => 2, 'is_active' => true]);
        foreach (['en' => 'LTR', 'fa-AF' => 'RTL', 'ps-AF' => 'RTL'] as $code => $direction) {
            DB::table('locales')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'text_direction' => $direction, 'is_active' => true]);
            DB::table('clinic_supported_locales')->updateOrInsert(['clinic_id' => 50, 'locale_code' => $code], ['is_enabled' => true, 'is_default' => $code === 'en']);
        }
        $this->lab = DentalLaboratory::factory()->create(['clinic_id' => 50]);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
    }

    /** @return array<string, mixed> */
    private function input(array $rows, bool $create = true, string $name = 'Zirconia crown'): array
    {
        return ['name' => $name, 'default_price' => '1500.50', 'currency_code' => 'AFN', 'translations' => $rows]
            + ($create ? ['code' => 'CROWN', 'laboratory_id' => $this->lab->id] : []);
    }

    private function service(array $rows = [], string $name = 'Zirconia crown'): LaboratoryService
    {
        $this->post(self::URL, $this->input($rows, name: $name))->assertSessionHasNoErrors();

        return LaboratoryService::where('clinic_id', 50)->orderByDesc('id')->firstOrFail();
    }

    private function row(string $locale = 'fa-AF', ?string $name = 'تاج', ?string $description = null): array
    {
        return ['locale_code' => $locale, 'display_name' => $name, 'description' => $description];
    }

    /** @return list<string> */
    private function events(): array
    {
        return AuditLog::where('entity_type', 'laboratory_service_translation')->orderBy('id')->pluck('action')->all();
    }

    public function test_create_update_archive_and_restore_are_audited(): void
    {
        $service = $this->service([$this->row(name: '  تاج ', description: "line one\nline two")]);
        $url = self::URL.'/'.$service->id;
        $stored = LaboratoryServiceTranslation::sole();
        $this->assertSame(['تاج', "line one\nline two", 50], [$stored->display_name, $stored->description, $stored->clinic_id]);

        // Only the translation changes: the service itself is untouched and no service audit is added.
        $edit = fn (array $row) => $this->put($url, $this->input([$row], false))->assertSessionHasNoErrors();
        $edit($this->row(name: 'روکش'));
        $edit($this->row(name: '', description: ''));
        $this->assertSame(0, LaboratoryServiceTranslation::count());
        $edit($this->row(name: 'تاج'));
        $this->assertSame('تاج', LaboratoryServiceTranslation::sole()->display_name);
        $this->assertSame(array_map(fn (string $event) => "clinic.laboratory_service_translation_$event", ['created', 'updated', 'archived', 'restored']), $this->events());
        $this->assertSame(1, AuditLog::where('entity_type', 'laboratory_service')->count());
        $edit($this->row(name: 'تاج'));
        $this->assertCount(4, $this->events());
    }

    public function test_bad_rows_are_refused_and_nothing_is_saved(): void
    {
        DB::table('clinic_supported_locales')->where(['clinic_id' => 50, 'locale_code' => 'ps-AF'])->update(['is_enabled' => false]);
        $cases = [
            [[$this->row(), $this->row()], 'translations.1.locale_code'],
            [[$this->row('ps-AF')], 'translations.0.locale_code'],
            [[$this->row(name: null, description: 'No name')], 'translations.0.display_name'],
            [[$this->row(name: str_repeat('a', 181))], 'translations.0.display_name'],
            [[[...$this->row(), 'state' => 'active']], 'translations.0.display_name'],
        ];
        foreach ($cases as [$rows, $field]) {
            $this->post(self::URL, $this->input($rows))->assertSessionHasErrors($field);
        }
        $this->assertSame(0, LaboratoryService::count());
        $this->assertSame(0, LaboratoryServiceTranslation::count());
    }

    public function test_the_shown_name_falls_back_and_is_searched_and_sorted(): void
    {
        DB::table('clinics')->where('id', 50)->update(['default_locale_code' => 'fa-AF']);
        $this->actor->forceFill(['locale_code' => 'ps-AF'])->save();
        $service = $this->service([$this->row(name: 'Zulu standard', description: 'Fallback text'), $this->row('ps-AF', 'Alpha reader')], 'Base name');
        $page = fn (array $expected, string $query = '') => $this->get(self::URL.$query)->assertOk()->assertInertia(fn (Assert $assert) => $assert
            ->where('services.data', fn ($rows) => collect($rows)->map(fn ($row) => [$row['display_name'], $row['description']])->all() === $expected));
        $page([['Alpha reader', 'Fallback text']]);
        $page([['Alpha reader', 'Fallback text']], '?q=zulu');
        $page([['Alpha reader', 'Fallback text']], '?q=base');
        $page([], '?q=nothing');
        LaboratoryServiceTranslation::where('locale_code', 'ps-AF')->delete();
        $page([['Zulu standard', 'Fallback text']]);
        LaboratoryServiceTranslation::where('locale_code', 'fa-AF')->delete();
        $page([['Base name', null]]);

        $this->put(self::URL.'/'.$service->id, $this->input([$this->row('ps-AF', 'Zed')], false, 'Base name'))->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input([], name: 'Middle') + [])->assertSessionHasErrors('code');
        $this->post(self::URL, ['code' => 'OTHER'] + $this->input([], name: 'Middle'))->assertSessionHasNoErrors();
        $page([['Middle', null], ['Zed', null]]);
        $page([['Zed', null], ['Middle', null]], '?dir=desc');
    }

    public function test_each_permission_is_needed(): void
    {
        $service = $this->service([$this->row()]);
        $url = self::URL.'/'.$service->id;
        $this->revoke(Permission::UPDATE_LABORATORY_SERVICE_TRANSLATIONS);
        $this->put($url, $this->input([$this->row(name: 'x')], false, 'Changed'))->assertForbidden();
        // The whole save is one transaction: the refused translation also undoes the service change.
        $this->assertSame('Zirconia crown', $service->fresh()->name);
        $this->revoke(Permission::CREATE_LABORATORY_SERVICE_TRANSLATIONS);
        $this->put($url, $this->input([$this->row('ps-AF')], false))->assertForbidden();
        $this->revoke(Permission::VIEW_LABORATORY_SERVICE_TRANSLATIONS);
        $this->actor->forceFill(['locale_code' => 'fa-AF'])->save();
        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('services.data.0.display_name', 'Zirconia crown')->where('services.data.0.translations', [])
            ->where('languages', [])->where('translationAbilities.view', false));
        $this->get(self::URL.'?q='.urlencode('تاج'))->assertInertia(fn (Assert $page) => $page->has('services.data', 0));
        $this->put($url, $this->input([$this->row(name: 'x')], false))->assertForbidden();
        $this->assertSame('تاج', LaboratoryServiceTranslation::sole()->display_name);
    }

    public function test_another_clinic_and_an_archived_service_are_refused(): void
    {
        $this->fixture(51, branchCode: 'OTHER');
        $foreignLab = DentalLaboratory::factory()->create(['clinic_id' => 51]);
        $foreign = LaboratoryService::factory()->create(['clinic_id' => 51, 'laboratory_id' => $foreignLab->id, 'name' => 'Foreign']);
        $this->put(self::URL.'/'.$foreign->id, $this->input([$this->row()], false))->assertNotFound();
        $this->get('/clinic/51/laboratory-services')->assertForbidden();
        $this->post('/clinic/51/laboratory-services', $this->input([$this->row()]))->assertForbidden();
        $this->assertSame(0, LaboratoryServiceTranslation::count());

        $service = $this->service([$this->row()]);
        $url = self::URL.'/'.$service->id;
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->put($url, $this->input([$this->row(name: 'x')], false))->assertNotFound();
        $this->assertSame('تاج', LaboratoryServiceTranslation::sole()->display_name);
    }

    public function test_case_lines_show_the_translated_name_without_the_translation_permission(): void
    {
        $service = $this->service([$this->row(name: 'تاج زرکونیا')]);
        $f = $this->fixture(50, branchCode: 'LABLINE');
        // A branch worker with the case permissions and no translation permission.
        $user = User::factory()->create(['scope' => 'clinic', 'locale_code' => 'fa-AF']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'lab_lines', 'name' => 'Lab staff', 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        foreach ([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES, Permission::VIEW_LABORATORY_CASE_ITEMS] as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', $code)->value('id')]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);
        $this->actingAs($user);
        $case = LaboratoryCase::factory()->create(['clinic_id' => 50, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'laboratory_id' => $this->lab->id]);
        LaboratoryCaseItem::factory()->create(['clinic_id' => 50, 'case_id' => $case->id, 'lab_service_id' => $service->id]);
        $url = "/clinics/50/branches/{$f['branch']}/laboratory-cases/{$case->id}/items";
        foreach (['', '?q='.urlencode('زرکونیا'), '?q=zirconia'] as $query) {
            $this->get($url.$query)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('items.data.0.service_name', 'تاج زرکونیا')->where('services.0.name', 'تاج زرکونیا'));
        }
    }

    public function test_the_database_guards_the_rows(): void
    {
        $service = $this->service([$this->row()]);
        $table = DB::table('laboratory_service_translations');
        $row = ['clinic_id' => 50, 'lab_service_id' => $service->id, 'locale_code' => 'ps-AF', 'display_name' => 'Name'];
        $this->fixture(51, branchCode: 'OTHER');
        foreach ([
            fn () => $table->insert([...$row, 'clinic_id' => 51]),
            fn () => $table->insert([...$row, 'locale_code' => 'zz']),
            fn () => $table->insert([...$row, 'display_name' => ' ']),
            fn () => $table->insert([...$row, 'locale_code' => 'fa-AF']),
            fn () => DB::table('laboratory_service_translations')->update(['locale_code' => 'en']),
            fn () => DB::table('laboratory_service_translations')->delete(),
        ] as $i => $write) {
            try {
                $write();
                $this->fail("Write $i was allowed.");
            } catch (QueryException) {
                $this->assertSame(1, DB::table('laboratory_service_translations')->count());
            }
        }
    }

    public function test_the_demo_seeder_adds_names_once(): void
    {
        $this->seed(DentalLaboratorySeeder::class);
        $this->seed(LaboratoryServiceSeeder::class);
        $this->seed(LaboratoryServiceTranslationSeeder::class);
        $count = LaboratoryServiceTranslation::count();
        $this->seed(LaboratoryServiceTranslationSeeder::class);
        $this->assertSame($count, LaboratoryServiceTranslation::count());
    }
}

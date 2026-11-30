<?php

namespace Tests\Feature;

use App\Enums\ClinicStatus;
use App\Models\Clinic;
use App\Models\Permission;
use App\Models\User;
use App\Services\Clinics\ClinicService;
use App\Services\Clinics\MainBranchCheck;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** P05.01 clinic onboarding: service rules, access, audit, listing and exports. */
class ClinicTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();

        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_create_normalises_starts_as_draft_and_is_audited(): void
    {
        $clinic = $this->service()->create($this->owner, $this->input(['code' => ' kbl-smile ', 'name' => ' Smile Dental ', 'short_name' => '']));

        $this->assertSame(['KBL-SMILE', 'Smile Dental', null, ClinicStatus::Draft], [$clinic->code, $clinic->name, $clinic->short_name, $clinic->fresh()->status]);
        $this->assertSame(1, $this->audits('clinic.created', $clinic->id));
        $this->assertSame(1, $clinic->branches()->count());
        $this->assertDatabaseHas('clinic_branches', [
            'clinic_id' => $clinic->id, 'code' => 'MAIN', 'status' => 'draft', 'is_main_branch' => true,
        ]);
    }

    public function test_invalid_input_is_rejected_without_writing(): void
    {
        $this->service()->create($this->owner, $this->input(['code' => 'KBL-SMILE']));

        foreach ([
            'code' => ['code' => 'KBL-SMILE'],
            'code ' => ['code' => 'K'],
            'code  ' => ['code' => 'KBL SMILE'],
            'name' => ['name' => "Bad\u{202E}name"],
            'facility_type' => ['facility_type' => 'spa'],
            'ownership_type' => ['ownership_type' => 'family'],
            'default_locale_code' => ['default_locale_code' => 'ps-AF'],
            'status' => ['status' => 'active'],
            'logo_storage_key' => ['logo_storage_key' => 'logos/x.png'],
        ] as $field => $override) {
            $this->assertInvalid(fn () => $this->service()->create($this->owner, $this->input(['code' => 'NEW-ONE', ...$override])), trim($field));
        }

        $this->assertDatabaseCount('clinics', 1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clinic.created')->count());
    }

    public function test_details_can_change_but_code_and_status_cannot_through_edit(): void
    {
        $clinic = $this->service()->create($this->owner, $this->input());

        $this->service()->update($this->owner, $clinic->id, $this->details(['name' => 'Smile Dental Centre', 'default_locale_code' => 'fa-AF']));
        $this->assertSame(['Smile Dental Centre', 'fa-AF'], [$clinic->fresh()->name, $clinic->fresh()->default_locale_code]);
        $this->assertSame(1, $this->audits('clinic.updated', $clinic->id));

        $this->service()->update($this->owner, $clinic->id, $this->details(['name' => 'Smile Dental Centre', 'default_locale_code' => 'fa-AF']));
        $this->assertSame(1, $this->audits('clinic.updated', $clinic->id), 'no change, no audit entry');

        $this->assertInvalid(fn () => $this->service()->update($this->owner, $clinic->id, [...$this->details(), 'code' => 'OTHER']), 'code');
        $this->assertInvalid(fn () => $this->service()->update($this->owner, $clinic->id, [...$this->details(), 'status' => 'active']), 'status');
    }

    public function test_activation_needs_a_main_branch(): void
    {
        $clinic = $this->service()->create($this->owner, $this->input());

        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $clinic->id, 'active'), 'status');
        $this->assertSame(ClinicStatus::Draft, $clinic->fresh()->status);
        $this->assertSame(0, $this->audits('clinic.activated', $clinic->id));
    }

    public function test_status_lifecycle_and_closed_is_final(): void
    {
        $this->app->instance(MainBranchCheck::class, new class extends MainBranchCheck
        {
            public function hasActiveMainBranch(Clinic $clinic): bool
            {
                return true;
            }
        });
        $clinic = $this->service()->create($this->owner, $this->input());

        $this->service()->changeStatus($this->owner, $clinic->id, 'active');
        $this->service()->changeStatus($this->owner, $clinic->id, 'suspended');
        $this->service()->changeStatus($this->owner, $clinic->id, 'active');
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $clinic->id, 'draft'), 'status');
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $clinic->id, 'open'), 'status');
        $this->service()->changeStatus($this->owner, $clinic->id, 'closed');

        $this->assertSame(ClinicStatus::Closed, $clinic->fresh()->status);
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $clinic->id, 'active'), 'status');
        $this->assertInvalid(fn () => $this->service()->update($this->owner, $clinic->id, $this->details(['name' => 'Reopened'])), 'status');
        $this->assertSame(2, $this->audits('clinic.activated', $clinic->id));
        $this->assertSame(1, $this->audits('clinic.suspended', $clinic->id));
        $this->assertSame(1, $this->audits('clinic.closed', $clinic->id));
    }

    public function test_clinic_and_inactive_users_can_never_change_clinics(): void
    {
        $clinic = $this->service()->create($this->owner, $this->input());

        foreach ([User::factory()->create(['scope' => 'clinic']), User::factory()->create(['is_active' => false])] as $actor) {
            foreach ([
                fn () => $this->service()->create($actor, $this->input(['code' => 'NEW-ONE'])),
                fn () => $this->service()->update($actor, $clinic->id, $this->details(['name' => 'Taken'])),
                fn () => $this->service()->changeStatus($actor, $clinic->id, 'closed'),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail('A clinic or inactive user changed a clinic.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
            }
        }

        $this->assertSame(ClinicStatus::Draft, $clinic->fresh()->status);
        $this->assertSame('Smile Dental', $clinic->fresh()->name);
    }

    public function test_model_protects_the_code_and_refuses_deletion(): void
    {
        $clinic = $this->service()->create($this->owner, $this->input());

        foreach ([fn () => tap($clinic->fresh(), fn (Clinic $c) => $c->code = 'OTHER')->save(), fn () => $clinic->fresh()->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A protected clinic change was saved.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('KBL-SMILE', $clinic->fresh()->code);
    }

    public function test_access_owner_view_only_role_manage_role_and_clinic_users(): void
    {
        $this->get(self::URL)->assertRedirect(route('login'));

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get(self::URL)->assertForbidden();
        $this->actingAs($stranger)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('can.viewClinics', false));

        $this->actingAs($this->owner)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/index')
            ->where('canManage', true)
            ->where('can.viewClinics', true));

        app(PermissionCatalog::class)->sync(true);
        $viewer = $this->userWith(Permission::VIEW_CLINICS);
        $this->actingAs($viewer)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->assertDatabaseCount('clinics', 0);

        $manager = $this->userWith(Permission::MANAGE_CLINICS);
        $this->actingAs($manager)->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('clinics', 1);

        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        config(['role-permissions.owner_user_id' => $clinicUser->id]);
        $this->actingAs($clinicUser)->get(self::URL)->assertForbidden();
    }

    public function test_http_create_edit_status_and_no_delete(): void
    {
        $this->actingAs($this->owner);

        $this->post(self::URL, $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $id = (int) Clinic::query()->value('id');
        $this->put(self::URL."/{$id}", $this->details(['name' => 'Renamed']))->assertSessionHasNoErrors();
        $this->put(self::URL."/{$id}", [...$this->details(), 'code' => 'OTHER'])->assertSessionHasErrors('code');
        $this->patch(self::URL."/{$id}/status", ['status' => 'active'])->assertSessionHasErrors('status');
        $this->patch(self::URL."/{$id}/status", ['status' => 'closed'])->assertSessionHasNoErrors();

        $this->delete(self::URL."/{$id}")->assertMethodNotAllowed();
        $this->put(self::URL.'/99999', $this->details())->assertNotFound();
        $this->put(self::URL.'/abc', $this->details())->assertNotFound();
        $this->assertSame(['Renamed', ClinicStatus::Closed], [Clinic::query()->value('name'), Clinic::query()->value('status')]);
    }

    public function test_listing_search_filters_sort_and_page_size(): void
    {
        $this->actingAs($this->owner);
        $this->service()->create($this->owner, $this->input(['code' => 'KBL-SMILE', 'name' => 'Smile Dental']));
        $this->service()->create($this->owner, $this->input(['code' => 'HRT-CARE', 'name' => 'Herat Care', 'short_name' => 'HC', 'facility_type' => 'polyclinic', 'ownership_type' => 'ngo']));
        $closed = $this->service()->create($this->owner, $this->input(['code' => 'MZR-50', 'name' => 'Mazar 50%_off']));
        $this->service()->changeStatus($this->owner, $closed->id, 'closed');

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('clinics.total', 3)
            ->where('clinics.data.0.code', 'HRT-CARE')
            ->where('clinics.data.0.allowed_statuses', ['active', 'closed'])
            ->where('filters', ['q' => '', 'status' => 'all', 'facility_type' => 'all', 'ownership_type' => 'all', 'sort' => 'name', 'dir' => 'asc', 'per_page' => 25])
            ->has('languageOptions', 2)
            ->where('locales.0.code', 'en'));

        $this->get(self::URL.'?q=hc')->assertInertia(fn (Assert $page) => $page->where('clinics.total', 1));
        $this->get(self::URL.'?q=kbl')->assertInertia(fn (Assert $page) => $page->where('clinics.data.0.code', 'KBL-SMILE'));
        $this->get(self::URL.'?q=%25_')->assertInertia(fn (Assert $page) => $page->where('clinics.total', 1)->where('clinics.data.0.code', 'MZR-50'));
        $this->get(self::URL.'?status=closed')->assertInertia(fn (Assert $page) => $page
            ->where('clinics.total', 1)->where('clinics.data.0.allowed_statuses', []));
        $this->get(self::URL.'?facility_type=polyclinic&ownership_type=ngo')->assertInertia(fn (Assert $page) => $page->where('clinics.total', 1));
        $this->get(self::URL.'?sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page->where('clinics.data.0.code', 'MZR-50'));
        $this->get(self::URL.'?per_page=10&sort=bogus&status=open')->assertInertia(fn (Assert $page) => $page
            ->where('filters.per_page', 10)->where('filters.sort', 'name')->where('filters.status', 'all'));
    }

    public function test_xlsx_export_uses_filters_and_writes_text(): void
    {
        if (! class_exists(Spreadsheet::class)) {
            $this->markTestSkipped('phpoffice/phpspreadsheet is not installed.');
        }
        $this->actingAs($this->owner);
        $this->service()->create($this->owner, $this->input(['code' => 'KBL-SMILE']));
        $this->service()->create($this->owner, $this->input(['code' => '0042', 'name' => 'Zero clinic', 'facility_type' => 'polyclinic']));

        $response = $this->get(self::URL.'/export/xlsx?facility_type=polyclinic')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $this->assertSame(['Code', 'Name', 'Short name', 'Facility type', 'Ownership', 'Status', 'Default language', 'Created'], $sheet->rangeToArray('A1:H1')[0]);
        $this->assertSame(['0042', 'Zero clinic'], $sheet->rangeToArray('A2:B2')[0]);
        $this->assertSame(['Polyclinic', 'Private', 'Draft', 'en'], $sheet->rangeToArray('D2:G2')[0]);
        $this->assertNull($sheet->getCell('A3')->getValue());
    }

    public function test_pdf_export_returns_a_pdf(): void
    {
        if (! class_exists(Mpdf::class)) {
            $this->markTestSkipped('mpdf/mpdf is not installed.');
        }
        $this->actingAs($this->owner);
        $this->service()->create($this->owner, $this->input());

        $this->assertStringStartsWith('%PDF', (string) $this->get(self::URL.'/export/pdf')->assertOk()->getContent());
    }

    public function test_dari_interface_translates_the_page(): void
    {
        $this->actingAs($this->owner)->post('/locale', ['locale' => 'fa-AF']);

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('direction', 'rtl')
            ->where('translations.Clinics', 'کلینیک‌ها')
            ->where('statusOptions.0', ['value' => 'draft', 'label' => 'پیش‌نویس']));
    }

    private function service(): ClinicService
    {
        return app(ClinicService::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return [
            'code' => 'KBL-SMILE',
            'name' => 'Smile Dental',
            'short_name' => null,
            'facility_type' => 'dental_clinic',
            'ownership_type' => 'private',
            'default_locale_code' => 'en',
            ...$overrides,
        ];
    }

    /**
     * Editable details only: the code is permanent, so edits must not send it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function details(array $overrides = []): array
    {
        $input = $this->input($overrides);
        unset($input['code']);

        return $input;
    }

    private function audits(string $action, int $clinicId): int
    {
        return DB::table('audit_logs')->where('action', $action)->where('entity_type', 'clinic')->where('entity_id', (string) $clinicId)->count();
    }

    private function userWith(string $permission): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'role_'.substr(md5($permission.$user->id), 0, 8), 'name' => $permission, 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => (int) DB::table('permissions')->where('code', $permission)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_by' => null, 'assigned_at' => now()]);

        return $user;
    }

    private function assertInvalid(callable $write, string $field): void
    {
        try {
            $write();
            $this->fail("Expected a validation error on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }
}

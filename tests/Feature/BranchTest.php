<?php

namespace Tests\Feature;

use App\Enums\BranchStatus;
use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicStatus;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicSetting;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\BranchService;
use App\Services\Clinics\ClinicLegalEntityService;
use App\Services\Clinics\ClinicService;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Clinic branches: schema rules, service rules, main branch, clinic activation, access and listing. */
class BranchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $clinicId;

    private int $legalEntityId;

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
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'XX', 'iso3' => 'XXX', 'english_name' => 'Retired land', 'is_active' => false],
        ]);
        DB::table('currencies')->insert([
            ['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => '؋', 'minor_units' => 2, 'is_active' => true],
            ['code' => 'OLD', 'english_name' => 'Old money', 'symbol' => null, 'minor_units' => 2, 'is_active' => false],
        ]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);

        // Most cases here build their own branches, so the clinic is written without the automatic main
        // branch (its creation is covered by test_new_clinic_gets_one_draft_main_branch).
        $this->clinicId = DB::table('clinics')->insertGetId([
            'code' => 'KBL-SMILE', 'name' => 'Smile Dental', 'facility_type' => 'dental_clinic',
            'ownership_type' => 'private', 'status' => 'draft', 'default_locale_code' => 'fa-AF',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        ClinicSetting::factory()->forClinic($this->clinicId)->create();
        $this->legalEntityId = $this->legalEntity($this->clinicId);
    }

    public function test_new_clinic_gets_one_draft_main_branch(): void
    {
        $clinic = app(ClinicService::class)->create($this->owner, [
            'code' => 'HRT-SMILE', 'name' => 'Herat Dental', 'facility_type' => 'dental_clinic',
            'ownership_type' => 'private', 'default_locale_code' => 'en',
        ]);

        $branch = ClinicBranch::query()->where('clinic_id', $clinic->id)->sole();
        $this->assertSame(['MAIN', 'Herat Dental'], [$branch->code, $branch->name]);
        $this->assertSame(BranchStatus::Draft, $branch->status);
        $this->assertTrue($branch->is_main_branch);
        $this->assertNull($branch->default_locale_code);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.created', 'entity_id' => $branch->id]);
    }

    public function test_schema_enforces_the_branch_rules(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'clinic_id', 'code', 'name', 'country_iso2', 'time_zone', 'currency_code', 'default_locale_code', 'status', 'is_main_branch', 'opened_on', 'created_at', 'updated_at', 'legal_entity_id'],
            array_column(Schema::getColumns('clinic_branches'), 'name'),
        );
        $indexes = array_column(Schema::getIndexes('clinic_branches'), 'name');
        foreach (['clinic_branches_code_unique', 'clinic_branches_tenant_unique', 'clinic_branches_one_main_unique'] as $index) {
            $this->assertContains($index, $indexes);
        }

        $this->ensureClinic(2);
        DB::table('clinic_supported_locales')->insert([
            'clinic_id' => 2, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false,
        ]);
        $otherEntity = $this->legalEntity(2);
        $this->row(['code' => 'MAIN']);
        $this->row(['code' => 'MAIN', 'clinic_id' => 2]);

        $invalid = [
            'same code in the same clinic' => ['code' => 'MAIN'],
            'lower-case code' => ['code' => 'north'],
            'code with a space' => ['code' => 'NORTH WING'],
            'one-character code' => ['code' => 'N'],
            'blank name' => ['code' => 'A1', 'name' => '  '],
            'unknown status' => ['code' => 'A2', 'status' => 'open'],
            'unknown clinic' => ['code' => 'A3', 'clinic_id' => 99],
            'unknown country' => ['code' => 'A4', 'country_iso2' => 'ZZ'],
            'unknown currency' => ['code' => 'A5', 'currency_code' => 'ZZZ'],
            'unknown language' => ['code' => 'A6', 'default_locale_code' => 'xx'],
            'blank time zone' => ['code' => 'A7', 'time_zone' => ' '],
            'active without a time zone' => ['code' => 'A8', 'status' => 'active', 'time_zone' => null, 'legal_entity_id' => $this->legalEntityId],
            'active without a country' => ['code' => 'A9', 'status' => 'active', 'country_iso2' => null, 'legal_entity_id' => $this->legalEntityId],
            'active without a legal entity' => ['code' => 'A10', 'status' => 'active'],
            'draft with an entity from another clinic' => ['code' => 'A11', 'legal_entity_id' => $otherEntity],
        ];
        foreach ($invalid as $case => $overrides) {
            try {
                $this->row($overrides);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->row(['code' => 'ACTIVE', 'status' => 'active', 'is_main_branch' => true, 'legal_entity_id' => $this->legalEntityId]);
        try {
            $this->row(['code' => 'SECOND', 'status' => 'active', 'is_main_branch' => true, 'legal_entity_id' => $this->legalEntityId]);
            $this->fail('Two main branches accepted.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $this->row(['code' => 'OTHER-MAIN', 'clinic_id' => 2, 'status' => 'active', 'is_main_branch' => true, 'legal_entity_id' => $otherEntity]);

        $this->expectException(QueryException::class);
        DB::table('clinics')->where('id', $this->clinicId)->delete();
    }

    public function test_active_branch_requires_a_registered_same_clinic_entity_and_blocks_retirement(): void
    {
        $this->ensureClinic(2);
        $other = $this->legalEntity(2);
        $branch = $this->make(['code' => 'ENTITY', 'legal_entity_id' => null]);
        $this->assertInvalid(fn () => $this->activate($branch->id), 'status');
        $this->assertInvalid(fn () => $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['legal_entity_id' => $other])), 'legal_entity_id');
        $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['legal_entity_id' => $this->legalEntityId]));
        $this->activate($branch->id);
        $this->assertInvalid(fn () => $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['legal_entity_id' => null])), 'legal_entity_id');

        $retire = fn () => app(ClinicLegalEntityService::class)->transition($this->owner, Clinic::findOrFail($this->clinicId), $this->legalEntityId, ClinicLegalEntityStatus::Retired);
        $this->assertInvalid($retire, 'registration_status');
        foreach ([
            fn () => DB::table('clinic_legal_entities')->where('id', $this->legalEntityId)->update(['registration_status' => 'retired']),
            fn () => DB::table('clinic_branches')->where('id', $branch->id)->update(['legal_entity_id' => null]),
        ] as $invalid) {
            try {
                DB::transaction($invalid);
                $this->fail('Expected the database to protect branch ownership.');
            } catch (QueryException) {
                $this->assertDatabaseHas('clinic_branches', ['id' => $branch->id, 'legal_entity_id' => $this->legalEntityId]);
            }
        }
        $this->service()->changeStatus($this->owner, $this->clinicId, $branch->id, 'suspended');
        $retire();
        $this->assertInvalid(fn () => $this->activate($branch->id), 'status');
    }

    public function test_migration_preserves_an_existing_active_branch_for_explicit_assignment(): void
    {
        $migration = require database_path('migrations/clinics/2026_11_29_100000_link_clinic_branches_to_legal_entities.php');
        $addressMigrations = array_map(
            static fn (string $file) => require database_path('migrations/clinics/'.$file.'.php'),
            [
                '2026_11_29_100100_create_branch_addresses_table',
                '2026_11_29_100200_protect_branch_address_identity',
                '2026_11_29_100300_require_inherited_branch_address_country',
                '2026_11_29_100400_create_branch_contacts_table',
                '2026_11_29_100500_create_branch_licenses_table',
                '2026_11_29_110000_create_branch_working_hours_table',
                '2026_11_29_120000_create_branch_translations_table',
                '2026_11_29_130000_create_branch_settings_table',
                '2026_11_29_140000_harden_branch_settings_and_document_templates',
                '2026_11_29_160000_create_branch_supported_locales_table',
            ],
        );
        // Later migrations add columns to document_templates, so they are rolled back first, as a real rollback would.
        array_push($addressMigrations,
            require database_path('migrations/clinics/2026_12_23_190000_extend_document_templates.php'),
            require database_path('migrations/clinics/2026_12_23_200000_restrict_branch_print_templates.php'),
        );
        // The branch table is rebuilt by renaming a copy, and SQLite then re-checks every trigger in the schema,
        // including later ones that name tables missing at this point. Legacy rename skips that check.
        DB::statement('PRAGMA legacy_alter_table = ON');
        foreach (array_reverse($addressMigrations) as $dependent) {
            $dependent->down();
        }
        $migration->down();
        $this->row(['id' => 41, 'code' => 'LEGACY', 'status' => 'active', 'is_main_branch' => true]);
        $migration->up();
        foreach ($addressMigrations as $dependent) {
            $dependent->up();
        }
        DB::statement('PRAGMA legacy_alter_table = OFF');
        // These two are forward-only, so there is nothing to roll back; the tables they change were just recreated.
        foreach (['2026_12_22_235000_align_branch_address_contract_and_soft_deletes', '2026_12_23_000000_align_branch_license_contract_and_soft_deletes'] as $file) {
            (require database_path('migrations/clinics/'.$file.'.php'))->up();
        }

        $this->assertDatabaseHas('clinic_branches', ['id' => 41, 'status' => 'active', 'is_main_branch' => true, 'legal_entity_id' => null]);
        $this->service()->update($this->owner, $this->clinicId, 41, $this->details(['name' => 'Legacy branch']));
        $clinics = app(ClinicService::class);
        $this->assertInvalid(fn () => $clinics->activate($this->owner, $this->clinicId), 'status');
        $this->service()->update($this->owner, $this->clinicId, 41, $this->details(['legal_entity_id' => $this->legalEntityId]));
        $clinics->activate($this->owner, $this->clinicId);
        $this->assertDatabaseHas('clinic_branches', ['id' => 41, 'legal_entity_id' => $this->legalEntityId]);
    }

    public function test_create_normalises_starts_as_draft_and_is_audited(): void
    {
        $branch = $this->make(['code' => ' main ', 'name' => ' Main branch ', 'country_iso2' => 'af', 'currency_code' => 'afn', 'opened_on' => '']);

        $this->assertSame(['MAIN', 'Main branch', 'AF', 'AFN', null], [$branch->code, $branch->name, $branch->country_iso2, $branch->currency_code, $branch->opened_on]);
        $fresh = $branch->fresh();
        $this->assertSame([BranchStatus::Draft, false, $this->clinicId], [$fresh->status, $fresh->is_main_branch, $fresh->clinic_id]);
        $this->assertSame(1, $this->audits('branch.created', $branch->id));

        $draft = app(BranchService::class)->create($this->owner, $this->clinicId, ['code' => 'BARE', 'name' => 'Bare draft']);
        $this->assertNull($draft->country_iso2);
    }

    public function test_invalid_input_is_rejected_without_writing(): void
    {
        $this->make(['code' => 'MAIN']);

        foreach ([
            'code' => ['code' => 'MAIN'],
            'code ' => ['code' => 'K'],
            'name' => ['code' => 'N1', 'name' => "Bad\u{202E}name"],
            'country_iso2' => ['code' => 'N2', 'country_iso2' => 'XX'],
            'currency_code' => ['code' => 'N3', 'currency_code' => 'OLD'],
            'default_locale_code' => ['code' => 'N4', 'default_locale_code' => 'ps-AF'],
            'time_zone' => ['code' => 'N5', 'time_zone' => 'Mars/Olympus'],
            'opened_on' => ['code' => 'N6', 'opened_on' => '28/11/2026'],
            'status' => ['code' => 'N7', 'status' => 'active'],
            'is_main_branch' => ['code' => 'N8', 'is_main_branch' => true],
            'clinic_id' => ['code' => 'N9', 'clinic_id' => 5],
        ] as $field => $overrides) {
            $this->assertInvalid(fn () => $this->make($overrides), trim($field));
        }
        $this->assertSame(1, ClinicBranch::query()->count());
    }

    public function test_validation_messages_name_fields_in_the_interface_language(): void
    {
        $url = "/platform/tenants/clinics/{$this->clinicId}/branches";
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => true]);

        foreach (['fa-AF', 'ps-AF'] as $locale) {
            $response = $this->actingAs($this->owner)->withSession(['locale' => $locale])
                ->post($url, ['code' => 'ONE', 'name' => '']);

            $response->assertSessionHasErrors('name');
            $message = session('errors')->first('name');
            $this->assertStringContainsString(__('Name', [], $locale), $message);
            $this->assertStringNotContainsString('name', $message);
        }
        $this->assertDatabaseMissing('clinic_branches', ['code' => 'ONE']);
    }

    public function test_same_code_is_allowed_in_another_clinic_and_missing_clinic_is_404(): void
    {
        $this->ensureClinic(2);
        $this->make(['code' => 'MAIN']);
        $this->make(['code' => 'MAIN', 'default_locale_code' => Clinic::findOrFail(2)->default_locale_code], 2);
        $this->assertSame(2, ClinicBranch::query()->where('code', 'MAIN')->count());

        $this->expectException(ModelNotFoundException::class);
        $this->make(['code' => 'X1'], 99);
    }

    public function test_update_changes_details_never_the_code_and_audits_only_changes(): void
    {
        $branch = $this->make(['code' => 'MAIN']);

        $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['name' => 'Renamed', 'time_zone' => 'Asia/Dubai']));
        $this->assertSame(['Renamed', 'Asia/Dubai', 'MAIN'], [$branch->fresh()->name, $branch->fresh()->time_zone, $branch->fresh()->code]);
        $this->assertSame(1, $this->audits('branch.updated', $branch->id));

        $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['name' => 'Renamed', 'time_zone' => 'Asia/Dubai']));
        $this->assertSame(1, $this->audits('branch.updated', $branch->id), 'no change, no audit entry');

        foreach (['code' => ['code' => 'NEW'], 'status' => ['status' => 'active'], 'is_main_branch' => ['is_main_branch' => true], 'clinic_id' => ['clinic_id' => 2]] as $field => $extra) {
            $this->assertInvalid(fn () => $this->service()->update($this->owner, $this->clinicId, $branch->id, [...$this->details(), ...$extra]), $field);
        }

        $this->activate($branch->id);
        $this->assertInvalid(fn () => $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['time_zone' => ''])), 'time_zone');
        $this->assertSame('Asia/Dubai', $branch->fresh()->time_zone);

        $this->ensureClinic(2);
        $this->expectException(ModelNotFoundException::class);
        $this->service()->update($this->owner, 2, $branch->id, $this->details());
    }

    public function test_status_lifecycle_and_closed_is_final(): void
    {
        $bare = app(BranchService::class)->create($this->owner, $this->clinicId, ['code' => 'BARE', 'name' => 'Bare draft']);
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $this->clinicId, $bare->id, 'active'), 'status');
        $this->assertSame(0, $this->audits('branch.activated', $bare->id));

        $branch = $this->make(['code' => 'MAIN']);
        foreach (['active', 'suspended', 'active'] as $status) {
            $this->service()->changeStatus($this->owner, $this->clinicId, $branch->id, $status);
        }
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $this->clinicId, $branch->id, 'draft'), 'status');
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $this->clinicId, $branch->id, 'open'), 'status');
        $this->service()->changeStatus($this->owner, $this->clinicId, $branch->id, 'closed');

        $this->assertSame(BranchStatus::Closed, $branch->fresh()->status);
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $this->clinicId, $branch->id, 'active'), 'status');
        $this->assertInvalid(fn () => $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['name' => 'Reopened'])), 'status');
        $this->assertSame(2, $this->audits('branch.activated', $branch->id));
        $this->assertSame(1, $this->audits('branch.suspended', $branch->id));
        $this->assertSame(1, $this->audits('branch.closed', $branch->id));
    }

    public function test_main_branch_swaps_in_one_step_and_must_be_active(): void
    {
        $first = $this->activeBranch('MAIN');
        $second = $this->activeBranch('NORTH');
        $draft = $this->make(['code' => 'SOUTH']);

        $this->assertInvalid(fn () => $this->service()->makeMain($this->owner, $this->clinicId, $draft->id), 'status');
        $this->service()->makeMain($this->owner, $this->clinicId, $first->id);
        $this->service()->makeMain($this->owner, $this->clinicId, $first->id);
        $this->assertSame(1, $this->audits('branch.main_changed', $first->id), 'already main: no audit entry');

        $this->service()->makeMain($this->owner, $this->clinicId, $second->id);
        $this->assertSame([false, true], [$first->fresh()->is_main_branch, $second->fresh()->is_main_branch]);
        $this->assertSame(1, ClinicBranch::query()->where('clinic_id', $this->clinicId)->where('is_main_branch', true)->count());
        $this->assertSame(1, $this->audits('branch.main_changed', $second->id));
    }

    public function test_clinic_activation_needs_an_active_main_branch_and_protects_it(): void
    {
        $clinics = app(ClinicService::class);
        $main = $this->activeBranch('MAIN');
        $other = $this->activeBranch('NORTH');

        // Active branches alone are not enough: one must be the main branch.
        $this->assertInvalid(fn () => $clinics->activate($this->owner, $this->clinicId), 'status');
        $this->service()->makeMain($this->owner, $this->clinicId, $main->id);
        $clinics->activate($this->owner, $this->clinicId);
        $this->assertSame('active', DB::table('clinics')->where('id', $this->clinicId)->value('status'));

        // While the clinic is active its main branch cannot be suspended or closed.
        foreach (['suspended', 'closed'] as $status) {
            $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $this->clinicId, $main->id, $status), 'status');
        }
        $this->assertSame(BranchStatus::Active, $main->fresh()->status);

        // Other branches are free to change.
        $this->service()->changeStatus($this->owner, $this->clinicId, $other->id, 'suspended');
        $this->assertSame(BranchStatus::Suspended, $other->fresh()->status);
    }

    public function test_main_can_move_on_once_another_branch_takes_over(): void
    {
        $clinics = app(ClinicService::class);
        $main = $this->activeBranch('MAIN');
        $other = $this->activeBranch('NORTH');
        $this->service()->makeMain($this->owner, $this->clinicId, $main->id);
        $clinics->activate($this->owner, $this->clinicId);

        $this->service()->makeMain($this->owner, $this->clinicId, $other->id);
        $this->service()->changeStatus($this->owner, $this->clinicId, $main->id, 'suspended');
        $this->assertSame(BranchStatus::Suspended, $main->fresh()->status);

        // Once the clinic is suspended, even the main branch can be suspended; re-activating the clinic then fails.
        $clinics->suspend($this->owner, $this->clinicId);
        $this->service()->changeStatus($this->owner, $this->clinicId, $other->id, 'suspended');
        $this->assertInvalid(fn () => $clinics->reactivate($this->owner, $this->clinicId), 'status');
        $this->assertSame(ClinicStatus::Suspended->value, DB::table('clinics')->where('id', $this->clinicId)->value('status'));
    }

    public function test_closed_clinic_branches_are_frozen(): void
    {
        $branch = $this->activeBranch('MAIN');
        DB::table('clinics')->where('id', $this->clinicId)->update(['status' => 'closed']);

        $this->assertInvalid(fn () => $this->make(['code' => 'NEW']), 'status');
        $this->assertInvalid(fn () => $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['name' => 'X'])), 'status');
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, $this->clinicId, $branch->id, 'suspended'), 'status');
        $this->assertInvalid(fn () => $this->service()->makeMain($this->owner, $this->clinicId, $branch->id), 'status');
    }

    public function test_models_protect_the_code_and_refuse_deletes(): void
    {
        $branch = $this->make(['code' => 'MAIN']);

        try {
            $branch->code = 'OTHER';
            $branch->save();
            $this->fail('The code was changed.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(LogicException::class);
        $branch->fresh()->delete();
    }

    public function test_clinic_and_inactive_users_cannot_change_branches(): void
    {
        foreach ([User::factory()->create(['scope' => 'clinic']), User::factory()->create(['is_active' => false])] as $actor) {
            try {
                $this->make(['code' => 'MAIN'], null, $actor);
                $this->fail('Created by a clinic or inactive user.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame(0, ClinicBranch::query()->count());
    }

    public function test_screen_access_listing_and_writes(): void
    {
        $url = "/platform/tenants/clinics/{$this->clinicId}/branches";
        $this->get($url)->assertRedirect('/login');

        $plain = User::factory()->create();
        $this->actingAs($plain)->get($url)->assertForbidden();
        $this->actingAs($plain)->post($url, $this->input())->assertForbidden();

        $this->actingAs($this->owner)->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('platform/tenants/clinics/branches/index')
                ->where('clinic.code', 'KBL-SMILE')
                ->has('branches.data', 0)
                ->where('canManage', true)
                ->has('countryOptions', 1)
                ->has('currencyOptions', 1)
                ->has('languageOptions', 1)
                ->where('languageOptions.0.code', 'fa-AF')
                ->where('timeZoneOptions', fn ($zones) => collect($zones)->contains('Asia/Kabul')));

        $this->actingAs($this->owner)->from($url);
        $this->post($url, $this->input(['code' => 'bad code']))->assertRedirect($url)->assertSessionHasErrors('code');
        $this->post($url, $this->input(['code' => 'MAIN']))->assertRedirect($url)->assertSessionHasNoErrors();
        $this->post($url, $this->input(['code' => 'NORTH', 'name' => 'North wing']))->assertSessionHasNoErrors();
        $this->post($url, $this->input(['code' => 'DRAFTY', 'name' => 'Old town', 'country_iso2' => '', 'time_zone' => '']))->assertSessionHasNoErrors();

        $ids = ClinicBranch::query()->orderBy('code')->pluck('id', 'code')->all();
        $this->put("{$url}/{$ids['MAIN']}", $this->details(['name' => 'Main wing']))->assertSessionHasNoErrors();
        $this->put("{$url}/{$ids['MAIN']}", [...$this->details(), 'code' => 'ZZ'])->assertSessionHasErrors('code');
        $this->patch("{$url}/{$ids['DRAFTY']}/status", ['status' => 'active'])->assertSessionHasErrors('status');
        $this->patch("{$url}/{$ids['MAIN']}/status", ['status' => 'active'])->assertSessionHasNoErrors();
        $this->patch("{$url}/{$ids['MAIN']}/main")->assertSessionHasNoErrors();
        $this->patch("{$url}/{$ids['NORTH']}/main")->assertSessionHasErrors('status');
        $this->delete("{$url}/{$ids['MAIN']}")->assertStatus(405);

        $this->ensureClinic(2);
        $this->put("/platform/tenants/clinics/2/branches/{$ids['MAIN']}", $this->details())->assertNotFound();

        $codes = fn (string $query): array => array_column(
            $this->actingAs($this->owner)->get($url.$query)->assertOk()->viewData('page')['props']['branches']['data'],
            'code',
        );
        $this->assertSame(['MAIN'], $codes('?status=active'));
        $this->assertSame(['NORTH'], $codes('?q=north'));
        $this->assertSame(['DRAFTY', 'MAIN', 'NORTH'], $codes('?sort=code'));
        $this->assertSame(['NORTH', 'MAIN', 'DRAFTY'], $codes('?sort=code&dir=desc'));
        $this->assertSame([], $codes('?q=50%25'));
        $this->assertSame(['DRAFTY', 'MAIN', 'NORTH'], $codes('?status=x&sort=code&per_page=7'));

        $this->actingAs($this->owner)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('filters.per_page', 25)
            ->where('branches.data.0.name', 'Main wing')
            ->where('branches.data.0.is_main_branch', true));
    }

    public function test_granted_role_can_view_but_manage_needs_its_own_permission(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $roleId = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'branch_reader', 'name' => 'Branch reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => (int) DB::table('permissions')->where('code', Permission::VIEW_CLINICS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => now()]);

        $url = "/platform/tenants/clinics/{$this->clinicId}/branches";
        $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->actingAs($user)->post($url, $this->input())->assertForbidden();
        $this->actingAs($user)->patch("{$url}/1/main")->assertForbidden();
    }

    public function test_branch_events_carry_their_clinic_and_branch(): void
    {
        $branch = $this->activeBranch('MAIN');
        $this->service()->update($this->owner, $this->clinicId, $branch->id, $this->details(['name' => 'Renamed']));
        $this->service()->makeMain($this->owner, $this->clinicId, $branch->id);

        $events = AuditLog::query()->where('entity_type', 'clinic_branch')->where('entity_id', (string) $branch->id)->get();

        $this->assertEqualsCanonicalizing(
            ['branch.created', 'branch.activated', 'branch.updated', 'branch.main_changed'],
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            $this->assertSame([$this->clinicId, $branch->id], [(int) $event->clinic_id, (int) $event->branch_id], $event->action);
            $this->assertTrue(app(AuditTrail::class)->verify($event), $event->action);
        }
    }

    private function service(): BranchService
    {
        return app(BranchService::class);
    }

    /** @param array<string, mixed> $input */
    private function make(array $input, ?int $clinicId = null, ?User $actor = null): ClinicBranch
    {
        if ($clinicId !== null && $clinicId !== $this->clinicId) {
            $input = ['legal_entity_id' => null, ...$input];
        }

        return $this->service()->create($actor ?? $this->owner, $clinicId ?? $this->clinicId, $this->input($input));
    }

    private function activeBranch(string $code): ClinicBranch
    {
        $branch = $this->make(['code' => $code]);
        $this->activate($branch->id);

        return $branch;
    }

    private function activate(int $id): void
    {
        $this->service()->changeStatus($this->owner, $this->clinicId, $id, 'active');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function details(array $overrides = []): array
    {
        return [
            'name' => 'Main branch',
            'country_iso2' => 'AF',
            'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN',
            'default_locale_code' => 'fa-AF',
            'opened_on' => '2026-01-15',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return ['code' => 'MAIN', ...$this->details(), 'legal_entity_id' => $this->legalEntityId, ...$overrides];
    }

    private function legalEntity(int $clinicId): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinicId, 'country_code' => 'AF', 'legal_name' => 'Branch operator',
            'registration_status' => 'registered', 'registration_number' => '001', 'registered_at' => '2020-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function row(array $overrides): void
    {
        DB::table('clinic_branches')->insert([
            'clinic_id' => $this->clinicId,
            'code' => 'MAIN',
            'name' => 'Branch',
            'country_iso2' => 'AF',
            'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN',
            'default_locale_code' => 'fa-AF',
            'status' => 'draft',
            'is_main_branch' => false,
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ]);
    }

    private function audits(string $action, int $branchId): int
    {
        return DB::table('audit_logs')->where('action', $action)->where('entity_type', 'clinic_branch')->where('entity_id', (string) $branchId)->count();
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

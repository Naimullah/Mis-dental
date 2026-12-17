<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Branches\ClinicBranch;
use App\Models\Localization\Locale;
use App\Models\Users\User;
use App\Services\Clinics\BranchTranslations;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** T02.07 branch_translations: database rules, service and HTTP access. */
class BranchTranslationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $branch;

    private int $other;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        if (DB::getDriverName() === 'pgsql') {
            $this->assertMatchesRegularExpression('/\At0207_acceptance_[a-f0-9]{12}\z/', DB::connection()->getConfig('database'));
            $this->assertSame('127.0.0.1', DB::connection()->getConfig('host'));
        } else {
            $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        }
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('locales')->insert([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main']);
        $this->other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other']);
        $this->url = "/platform/tenants/clinics/50/branches/{$this->branch}/translations";
    }

    private function row(array $override = []): array
    {
        return array_merge(['clinic_id' => 50, 'branch_id' => $this->branch, 'locale_code' => 'fa-AF', 'display_name' => 'شعبه مرکزی', 'public_description' => null], $override);
    }

    private function rejects(array $override, string $why): void
    {
        try {
            DB::transaction(fn () => DB::table('branch_translations')->insert($this->row($override)));
            $this->fail("Accepted: {$why}");
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function save(string $locale, array $data, ?int $branch = null): void
    {
        app(BranchTranslations::class)->save($this->owner, Clinic::findOrFail(50), ClinicBranch::findOrFail($branch ?? $this->branch), Locale::findOrFail($locale), $data);
    }

    public function test_the_table_has_exactly_the_approved_columns_and_rejects_invalid_rows(): void
    {
        $this->assertSame(['clinic_id', 'branch_id', 'locale_code', 'display_name', 'public_description', 'deleted_at'], Schema::getColumnListing('branch_translations'));
        DB::table('branch_translations')->insert($this->row(['display_name' => str_repeat('ب', 180), 'public_description' => str_repeat('x', 4000)]));
        $this->rejects([], 'duplicate branch and language');
        $this->rejects(['locale_code' => 'ps-AF', 'display_name' => ''], 'blank name');
        $this->rejects(['locale_code' => 'ps-AF', 'display_name' => '   '], 'whitespace name');
        $this->rejects(['locale_code' => 'ps-AF', 'display_name' => str_repeat('a', 181)], 'long name');
        $this->rejects(['locale_code' => 'ps-AF', 'display_name' => null], 'null name');
        $this->rejects(['locale_code' => 'ps-AF', 'public_description' => ' '], 'blank description');
        $this->rejects(['locale_code' => 'ps-AF', 'public_description' => str_repeat('x', 4001)], 'long description');
        $this->rejects(['locale_code' => 'xx-XX'], 'unknown language');
        $this->rejects(['locale_code' => 'ps-AF', 'branch_id' => 999], 'unknown branch');
        $this->rejects(['locale_code' => 'ps-AF', 'clinic_id' => 999], 'unknown clinic');
        $this->rejects(['locale_code' => 'ps-AF', 'clinic_id' => 51], 'branch of another clinic');
        $this->assertSame(1, DB::table('branch_translations')->count());
    }

    public function test_identity_is_immutable_and_parents_cannot_be_deleted(): void
    {
        DB::table('branch_translations')->insert($this->row());
        foreach (['clinic_id' => 51, 'branch_id' => $this->other, 'locale_code' => 'ps-AF'] as $column => $value) {
            try {
                DB::transaction(fn () => DB::table('branch_translations')->update([$column => $value]));
                $this->fail("Changed {$column}");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
        DB::table('branch_translations')->update(['display_name' => 'Renamed']);
        foreach ([['clinic_branches', 'id', $this->branch], ['locales', 'code', 'fa-AF']] as [$table, $column, $value]) {
            try {
                DB::transaction(fn () => DB::table($table)->where($column, $value)->delete());
                $this->fail("Deleted from {$table}");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_service_saves_updates_removes_and_audits_without_texts(): void
    {
        $this->save('fa-AF', ['display_name' => 'نام شعبه', 'public_description' => 'توضیح']);
        $this->save('fa-AF', ['display_name' => 'نام شعبه', 'public_description' => 'توضیح']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'branch.translation_created')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'branch.translation_updated')->count());
        $this->save('fa-AF', ['display_name' => 'نام تازه']);
        $this->assertNull(DB::table('branch_translations')->value('public_description'));
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'branch.translation_updated', 'clinic_id' => 50, 'entity_id' => "{$this->branch}:fa-AF"])->count());
        $this->assertStringNotContainsString('نام', DB::table('audit_logs')->get()->toJson(JSON_UNESCAPED_UNICODE));

        $remove = fn () => app(BranchTranslations::class)->remove($this->owner, Clinic::findOrFail(50), ClinicBranch::findOrFail($this->branch), Locale::findOrFail('fa-AF'));
        $remove();
        $remove();
        $this->assertSame(0, DB::table('branch_translations')->whereNull('deleted_at')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'branch.translation_removed')->count());
    }

    public function test_inactive_languages_and_closed_records_are_refused(): void
    {
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => false]);
        try {
            $this->save('ps-AF', ['display_name' => 'X']);
            $this->fail('Accepted an inactive language');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('locale_code', $e->errors());
        }
        DB::table('clinic_branches')->where('id', $this->branch)->update(['status' => 'closed']);
        try {
            $this->save('fa-AF', ['display_name' => 'X']);
            $this->fail('Changed a closed branch');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame(0, DB::table('branch_translations')->count());
    }

    public function test_http_flow_validation_scope_and_access(): void
    {
        $user = User::factory()->create();
        $values = ['display_name' => "شعبه\u{200C}مرکزی", 'public_description' => "خط اول\r\nخط دوم"];
        $this->put("{$this->url}/fa-AF", $values)->assertRedirect(route('login'));
        $this->actingAs($user)->get($this->url)->assertForbidden();
        $this->actingAs($user)->put("{$this->url}/fa-AF", $values)->assertForbidden();

        $this->actingAs($this->owner);
        $this->put("{$this->url}/fa-AF", $values)->assertSessionHasNoErrors();
        $this->assertSame("خط اول\nخط دوم", DB::table('branch_translations')->value('public_description'));
        $this->putJson("{$this->url}/fa-AF", [...$values, 'clinic_id' => 51])->assertUnprocessable()->assertJsonValidationErrors('clinic_id');
        $this->putJson("{$this->url}/fa-AF", [...$values, 'locale_code' => 'ps-AF'])->assertUnprocessable()->assertJsonValidationErrors('locale_code');
        $this->putJson("{$this->url}/fa-AF", ['display_name' => str_repeat('a', 181)])->assertUnprocessable()->assertJsonValidationErrors('display_name');
        $this->putJson("{$this->url}/fa-AF", ['display_name' => "Unsafe\u{202E}"])->assertUnprocessable()->assertJsonValidationErrors('display_name');
        $this->put("{$this->url}/zz", ['display_name' => 'X'])->assertNotFound();
        $this->put("/platform/tenants/clinics/51/branches/{$this->branch}/translations/fa-AF", $values)->assertNotFound();

        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/branches/translations/index')
            ->has('translationLocales', 3)->where('translationLocales.0.english_name', 'English')
            ->where('branchTranslationRows.0.locale_code', 'fa-AF')
            ->has('locales')->has('translations')->where('canManage', true));
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => false]);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->has('translationLocales', 2));

        $this->delete("{$this->url}/fa-AF")->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('branch_translations')->whereNull('deleted_at')->count());
        DB::table('clinic_branches')->where('id', $this->branch)->update(['status' => 'closed']);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    }

    public function test_branch_listing_resolves_one_enabled_translation_without_mixing_fields(): void
    {
        DB::table('clinic_supported_locales')->insert([
            'clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false,
        ]);
        DB::table('clinic_branches')->where('id', $this->branch)->update(['default_locale_code' => 'fa-AF']);
        $this->save('fa-AF', ['display_name' => 'مرکز', 'public_description' => 'توضیحات']);
        $this->save('ps-AF', ['display_name' => 'مرکزي']);
        $this->actingAs($this->owner)->withSession(['locale' => 'ps-AF']);
        $url = '/platform/tenants/clinics/50/branches';
        $this->get($url.'?q='.rawurlencode('مرکزي'))->assertInertia(fn (Assert $page) => $page
            ->has('branches.data', 1)
            ->where('branches.data.0.localized_name', 'مرکزي')
            ->where('branches.data.0.public_description', null));
        DB::table('locales')->where('code', 'ps-AF')->update(['is_active' => false]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('branches.data.0.localized_name', 'مرکز')
            ->where('branches.data.0.public_description', 'توضیحات'));
        DB::table('locales')->where('code', 'fa-AF')->update(['is_active' => false]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('branches.data.0.localized_name', 'Main')
            ->where('branches.data.0.public_description', null));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Tutorials\TutorialStep;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Tutorials\TutorialGuide;
use App\Services\Tutorials\TutorialProgressService;
use App\Services\Tutorials\TutorialStepService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** P05.02 tutorial steps and P05.03 tutorial progress. */
class TutorialTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/tutorial-steps';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        config(['app.fallback_locale' => 'en']);

        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa', 'english_name' => 'Persian', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
        DB::table('roles')->insert([
            ['clinic_id' => null, 'code' => 'platform_admin', 'name' => 'Platform Administrator', 'scope' => 'platform', 'is_system' => true],
            ['clinic_id' => null, 'code' => 'dentist', 'name' => 'Dentist', 'scope' => 'clinic', 'is_system' => true],
        ]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_schemas_match_the_specification(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'step_code', 'locale_code', 'title', 'description', 'sort_order', 'applies_to_role', 'is_active'],
            array_column(Schema::getColumns('tutorial_steps'), 'name'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'clinic_id', 'user_id', 'step_code', 'completed_at'],
            array_column(Schema::getColumns('tutorial_progress'), 'name'),
        );

        $this->row('welcome', 'en');
        $invalid = [
            'same step and language' => fn () => $this->row('welcome', 'en'),
            'upper-case code' => fn () => $this->row('Welcome', 'fa'),
            'code with a space' => fn () => $this->row('wel come', 'fa'),
            'blank title' => fn () => $this->row('blank', 'en', ['title' => '  ']),
            'order too high' => fn () => $this->row('late', 'en', ['sort_order' => 10000]),
            'unknown language' => fn () => $this->row('welcome', 'xx'),
        ];
        foreach ($invalid as $case => $insert) {
            try {
                $insert();
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $user = User::factory()->create();
        $this->ensureClinic(9);
        DB::table('tutorial_progress')->insert(['clinic_id' => null, 'user_id' => $user->id, 'step_code' => 'welcome', 'completed_at' => now()]);
        DB::table('tutorial_progress')->insert(['clinic_id' => 9, 'user_id' => $user->id, 'step_code' => 'welcome', 'completed_at' => now()]);
        foreach ([null, 9] as $clinic) {
            try {
                DB::table('tutorial_progress')->insert(['clinic_id' => $clinic, 'user_id' => $user->id, 'step_code' => 'welcome', 'completed_at' => now()]);
                $this->fail('Duplicate progress accepted.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(QueryException::class);
        DB::table('users')->where('id', $user->id)->delete();
    }

    public function test_create_normalises_validates_and_audits(): void
    {
        $step = $this->steps()->create($this->owner, $this->input(['step_code' => ' Clinic.Add_Branch ', 'applies_to_role' => 'platform_admin']));

        $this->assertSame(['clinic.add_branch', 'en', 'platform_admin', true], [$step->step_code, $step->locale_code, $step->applies_to_role, $step->is_active]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'tutorial_step.created')->where('entity_id', 'clinic.add_branch')->count());

        foreach ([
            'step_code' => ['step_code' => 'clinic.add_branch'],
            'locale_code' => ['locale_code' => 'ps-AF'],
            'applies_to_role' => ['applies_to_role' => 'nobody'],
            'sort_order' => ['sort_order' => 10000],
            'title' => ['title' => "Bad\u{202E}"],
            'description' => ['description' => str_repeat('d', 4001)],
        ] as $field => $override) {
            $this->assertRejected(fn () => $this->steps()->create($this->owner, $this->input(['step_code' => 'other', ...$override])), $field);
        }
        $this->assertSame(1, TutorialStep::query()->count());
    }

    public function test_languages_copy_settings_and_settings_apply_to_every_language(): void
    {
        $this->steps()->create($this->owner, $this->input(['sort_order' => 5, 'applies_to_role' => 'dentist']));

        $dari = $this->steps()->saveLanguage($this->owner, 'welcome', 'fa-AF', ['title' => 'خوش آمدید', 'description' => "سطر اول\r\nسطر دوم"]);
        $this->assertSame([5, 'dentist', true, "سطر اول\nسطر دوم"], [$dari->sort_order, $dari->applies_to_role, $dari->is_active, $dari->description]);
        $this->steps()->saveLanguage($this->owner, 'welcome', 'fa-AF', ['title' => 'خوش آمدید!', 'description' => 'متن']);
        $this->assertSame(2, TutorialStep::query()->count());

        $this->assertRejected(fn () => $this->steps()->saveLanguage($this->owner, 'welcome', 'ps-AF', ['title' => 'x', 'description' => 'y']), 'locale_code');
        $this->assertRejected(fn () => $this->steps()->saveLanguage($this->owner, 'welcome', 'fa', ['title' => 'x', 'description' => 'y', 'sort_order' => 1]), 'sort_order');

        $this->steps()->updateSettings($this->owner, 'welcome', ['sort_order' => 2, 'applies_to_role' => '', 'is_active' => false]);
        $this->assertSame([[2, null, 0], [2, null, 0]], TutorialStep::query()->orderBy('locale_code')->get()
            ->map(fn (TutorialStep $row): array => [$row->sort_order, $row->applies_to_role, (int) $row->is_active])->all());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'tutorial_step.updated')->count());

        $this->steps()->updateSettings($this->owner, 'welcome', ['sort_order' => 2, 'applies_to_role' => null, 'is_active' => false]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'tutorial_step.updated')->count(), 'no change, no audit entry');
        $this->assertRejected(fn () => $this->steps()->updateSettings($this->owner, 'welcome', ['sort_order' => 1, 'is_active' => true, 'title' => 'x']), 'title');

        $this->expectException(HttpException::class);
        $this->steps()->updateSettings($this->owner, 'missing.step', ['sort_order' => 1, 'is_active' => true]);
    }

    public function test_clinic_and_inactive_users_cannot_manage_steps(): void
    {
        foreach ([User::factory()->create(['scope' => 'clinic']), User::factory()->create(['is_active' => false])] as $actor) {
            try {
                $this->steps()->create($actor, $this->input());
                $this->fail('Created by a clinic or inactive user.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame(0, TutorialStep::query()->count());
    }

    public function test_guide_picks_language_audience_and_order(): void
    {
        $user = User::factory()->create();
        $this->row('welcome', 'en', ['title' => 'Welcome', 'sort_order' => 1]);
        $this->row('welcome', 'fa', ['title' => 'Persian welcome', 'sort_order' => 1]);
        $this->row('welcome', 'fa-AF', ['title' => 'Dari welcome', 'sort_order' => 1]);
        $this->row('admin_only', 'en', ['title' => 'Admin', 'sort_order' => 0, 'applies_to_role' => 'platform_admin']);
        $this->row('dentist_only', 'en', ['title' => 'Dentist', 'applies_to_role' => 'dentist']);
        $this->row('hidden', 'en', ['is_active' => false]);
        $this->row('pashto_only', 'ps-AF', ['title' => 'Pashto only']);

        $codes = fn (array $steps): array => array_column($steps, 'step_code');
        $this->assertSame(['welcome'], $codes($this->guide()->stepsFor($user, 'en')));
        $this->assertSame('Dari welcome', $this->guide()->stepsFor($user, 'fa-AF')[0]['title']);

        DB::table('tutorial_steps')->where(['step_code' => 'welcome', 'locale_code' => 'fa-AF'])->delete();
        $this->assertSame('Persian welcome', $this->guide()->stepsFor($user, 'fa-AF')[0]['title'], 'base language');
        $this->assertSame('Welcome', $this->guide()->stepsFor($user, 'de')[0]['title'], 'default language');

        $role = (int) DB::table('roles')->where('code', 'platform_admin')->value('id');
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_by' => null, 'assigned_at' => now()]);
        $this->assertSame(['admin_only', 'welcome'], $codes($this->guide()->stepsFor($user, 'en')));
    }

    public function test_progress_is_personal_idempotent_and_only_for_offered_steps(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->row('welcome', 'en');
        $this->row('dentist_only', 'en', ['applies_to_role' => 'dentist']);
        $this->row('hidden', 'en', ['is_active' => false]);

        $this->progress()->complete($user, 'welcome');
        $this->progress()->complete($user, 'welcome');
        $this->progress()->complete($other, 'welcome');
        $this->assertSame(1, DB::table('tutorial_progress')->where('user_id', $user->id)->count());
        $this->assertNull(DB::table('tutorial_progress')->where('user_id', $user->id)->value('clinic_id'));
        $this->assertNotNull($this->guide()->stepsFor($user, 'en')[0]['completed_at']);

        foreach (['dentist_only', 'hidden', 'missing'] as $code) {
            try {
                $this->progress()->complete($user, $code);
                $this->fail("Completed a step not offered: {$code}");
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
        }

        $this->progress()->uncomplete($user, 'welcome');
        $this->assertSame(0, DB::table('tutorial_progress')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('tutorial_progress')->where('user_id', $other->id)->count(), 'other users are untouched');

        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->expectException(HttpException::class);
        $this->progress()->complete($clinicUser, 'welcome');
    }

    public function test_management_screen_is_for_the_owner_and_granted_roles(): void
    {
        $this->get(self::URL)->assertRedirect('/login');

        $plain = User::factory()->create();
        $this->actingAs($plain)->get(self::URL)->assertForbidden();
        $this->actingAs($plain)->post(self::URL, $this->input())->assertForbidden();

        $this->actingAs($this->owner)->get(self::URL)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('platform/tenants/tutorial-steps/index')
                ->has('steps.data', 0)
                ->has('languageOptions', 3)
                ->has('roleOptions', 2));

        app(PermissionCatalog::class)->sync(true);
        $role = (int) DB::table('roles')->where('code', 'platform_admin')->value('id');
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => (int) DB::table('permissions')->where('code', Permission::MANAGE_TUTORIALS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $plain->id, 'role_id' => $role, 'assigned_by' => null, 'assigned_at' => now()]);
        $this->actingAs($plain)->get(self::URL)->assertOk();
        $this->actingAs($plain)->from(self::URL)->post(self::URL, $this->input())->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertSame(1, TutorialStep::query()->count());
    }

    public function test_http_writes_validate_and_save(): void
    {
        $this->actingAs($this->owner)->from(self::URL);

        $this->post(self::URL, $this->input(['step_code' => 'Bad Code']))->assertRedirect(self::URL)->assertSessionHasErrors('step_code');
        $this->post(self::URL, $this->input())->assertRedirect(self::URL)->assertSessionHasNoErrors();

        $this->put(self::URL.'/welcome/languages/fa-AF', ['title' => 'خوش آمدید', 'description' => 'متن'])->assertSessionHasNoErrors();
        $this->put(self::URL.'/welcome/languages/fa-AF', ['title' => 'x', 'description' => 'y', 'is_active' => false])->assertSessionHasErrors('is_active');
        $this->put(self::URL.'/welcome', ['sort_order' => 7, 'applies_to_role' => null, 'is_active' => false])->assertSessionHasNoErrors();
        $this->put(self::URL.'/missing.step', ['sort_order' => 1, 'is_active' => true])->assertNotFound();
        $this->delete(self::URL.'/welcome')->assertStatus(405);

        $this->assertSame([7, 7], TutorialStep::query()->pluck('sort_order')->all());
        $this->assertSame([false, false], TutorialStep::query()->pluck('is_active')->map(fn ($value) => (bool) $value)->all());
    }

    public function test_listing_groups_languages_and_filters(): void
    {
        $this->row('welcome', 'en', ['title' => 'Welcome', 'sort_order' => 3]);
        $this->row('welcome', 'fa-AF', ['title' => 'Dari welcome', 'sort_order' => 3]);
        $this->row('admin.tour', 'en', ['title' => 'Admin tour', 'sort_order' => 1, 'applies_to_role' => 'platform_admin']);
        $this->row('retired', 'fa', ['title' => 'Old step', 'sort_order' => 2, 'is_active' => false]);

        $codes = function (string $query): array {
            $steps = $this->actingAs($this->owner)->get(self::URL.$query)->assertOk()->viewData('page')['props']['steps']['data'];

            return array_column($steps, 'step_code');
        };

        $this->assertSame(['admin.tour', 'retired', 'welcome'], $codes(''));
        $this->assertSame(['welcome', 'retired', 'admin.tour'], $codes('?sort=sort_order&dir=desc'));
        $this->assertSame(['admin.tour', 'retired', 'welcome'], $codes('?sort=step_code'));
        $this->assertSame(['retired', 'welcome'], $codes('?audience=everyone'));
        $this->assertSame(['admin.tour'], $codes('?audience=platform_admin'));
        $this->assertSame(['retired'], $codes('?status=inactive'));
        $this->assertSame(['admin.tour', 'welcome'], $codes('?status=active'));
        $this->assertSame(['welcome'], $codes('?locale=fa-AF'));
        $this->assertSame(['welcome'], $codes('?q=dari'));
        $this->assertSame([], $codes('?q=50%25'));
        $this->assertSame(['admin.tour', 'retired', 'welcome'], $codes('?audience=nobody&status=x&sort=title&locale=xx&per_page=7'));

        $this->actingAs($this->owner)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('filters.audience', 'all')
            ->where('filters.per_page', 25)
            ->where('steps.data.2.title', 'Welcome')
            ->has('steps.data.2.languages', 2));
    }

    public function test_getting_started_page_and_ticking(): void
    {
        $this->get('/getting-started')->assertRedirect('/login');
        $this->row('welcome', 'en', ['title' => 'Welcome']);
        $this->row('hidden', 'en', ['is_active' => false]);

        $user = User::factory()->create();
        $this->actingAs($user)->get('/getting-started')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('getting-started')
                ->where('canTrack', true)
                ->has('steps', 1)
                ->where('steps.0.step_code', 'welcome')
                ->where('steps.0.completed_at', null));

        $this->actingAs($user)->from('/getting-started')->post('/getting-started/welcome/complete')->assertRedirect('/getting-started');
        $this->actingAs($user)->post('/getting-started/welcome/complete')->assertRedirect();
        $this->assertSame(1, DB::table('tutorial_progress')->where('user_id', $user->id)->count());
        $this->actingAs($user)->post('/getting-started/hidden/complete')->assertNotFound();
        $this->actingAs($user)->delete('/getting-started/welcome/complete')->assertRedirect();
        $this->assertSame(0, DB::table('tutorial_progress')->count());

        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($clinicUser)->get('/getting-started')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canTrack', false));
        $this->actingAs($clinicUser)->post('/getting-started/welcome/complete')->assertForbidden();
        $this->assertSame(0, DB::table('tutorial_progress')->count());
    }

    private function steps(): TutorialStepService
    {
        return app(TutorialStepService::class);
    }

    private function guide(): TutorialGuide
    {
        return app(TutorialGuide::class);
    }

    private function progress(): TutorialProgressService
    {
        return app(TutorialProgressService::class);
    }

    /** @return array<string, mixed> */
    private function input(array $overrides = []): array
    {
        return [
            'step_code' => 'welcome',
            'locale_code' => 'en',
            'title' => 'Welcome',
            'description' => 'Start here.',
            'sort_order' => 0,
            'applies_to_role' => null,
            'is_active' => true,
            ...$overrides,
        ];
    }

    private function row(string $code, string $locale, array $overrides = []): void
    {
        DB::table('tutorial_steps')->insert([
            'step_code' => $code,
            'locale_code' => $locale,
            'title' => 'Title',
            'description' => 'Text',
            'sort_order' => 0,
            'applies_to_role' => null,
            'is_active' => true,
            ...$overrides,
        ]);
    }

    private function assertRejected(callable $action, string $field): void
    {
        try {
            $action();
            $this->fail("Accepted invalid {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }
}

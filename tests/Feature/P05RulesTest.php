<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Clinics\ClinicService;
use App\Services\Tutorials\TutorialStepService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** P05 guide eligibility, service authorization, clinic audit attribution and step listing. */
class P05RulesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        config(['app.fallback_locale' => 'en']);
        DB::table('locales')->insertOrIgnore([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_a_step_the_guide_does_not_show_cannot_be_completed(): void
    {
        $this->step('visible', 'en');
        $this->step('disabled_language', 'ps-AF');
        $this->step('other_language', 'fa-AF');
        $user = User::factory()->create();

        $this->actingAs($user)->get('/getting-started')->assertInertia(fn (Assert $page) => $page
            ->has('steps', 1)->where('steps.0.step_code', 'visible'));
        $this->post('/getting-started/disabled_language/complete')->assertNotFound();
        $this->post('/getting-started/other_language/complete')->assertNotFound();
        $this->assertDatabaseCount('tutorial_progress', 0);

        // The same step is offered, and can be ticked, in its own language.
        $this->withSession(['locale' => 'fa-AF'])->post('/getting-started/other_language/complete')->assertRedirect();
        $this->assertDatabaseHas('tutorial_progress', ['user_id' => $user->id, 'step_code' => 'other_language']);
    }

    public function test_services_require_the_same_ability_as_their_routes(): void
    {
        $plain = User::factory()->create();
        foreach ([
            fn () => app(TutorialStepService::class)->create($plain, []),
            fn () => app(TutorialStepService::class)->saveLanguage($plain, 'welcome', 'en', []),
            fn () => app(TutorialStepService::class)->updateSettings($plain, 'welcome', []),
            fn () => app(ClinicService::class)->create($plain, []),
            fn () => app(ClinicService::class)->update($plain, 1, []),
            fn () => app(ClinicService::class)->activate($plain, 1),
        ] as $call) {
            try {
                $call();
                $this->fail('A user without the ability reached the service.');
            } catch (AuthorizationException|HttpException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertDatabaseCount('clinics', 0);
        $this->assertDatabaseCount('tutorial_steps', 0);
    }

    public function test_clinic_events_carry_the_clinic_and_activation_without_a_ready_main_branch_is_refused(): void
    {
        $clinic = app(ClinicService::class)->create($this->owner, [
            'code' => 'PROBE', 'name' => 'Probe clinic', 'facility_type' => 'dental_clinic', 'ownership_type' => 'private', 'default_locale_code' => 'en',
        ]);

        try {
            app(ClinicService::class)->activate($this->owner, $clinic->id);
            $this->fail('Activated without an active main branch.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame('draft', DB::table('clinics')->where('id', $clinic->id)->value('status'));

        $events = AuditLog::query()->whereIn('action', ['clinic.created', 'branch.created'])->get();
        $this->assertCount(2, $events);
        $this->assertSame([$clinic->id], $events->pluck('clinic_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    public function test_step_listing_sorts_and_pages_without_overlap(): void
    {
        foreach (range(1, 12) as $number) {
            $this->step(sprintf('step_%02d', $number), 'en', ['sort_order' => 13 - $number]);
        }
        $codes = fn (string $query): array => array_column($this->actingAs($this->owner)
            ->get('/platform/tenants/tutorial-steps'.$query)->viewData('page')['props']['steps']['data'], 'step_code');

        $this->assertSame('step_01', $codes('?sort=step_code&per_page=10')[0]);
        $this->assertSame('step_12', $codes('?sort=step_code&dir=desc&per_page=10')[0]);
        $this->assertSame('step_12', $codes('?sort=sort_order&per_page=10')[0]);
        $first = $codes('?sort=step_code&per_page=10');
        $second = $codes('?sort=step_code&per_page=10&page=2');
        $this->assertSame([10, 2, []], [count($first), count($second), array_values(array_intersect($first, $second))]);
    }

    /** @param array<string, mixed> $overrides */
    private function step(string $code, string $locale, array $overrides = []): void
    {
        $id = DB::table('tutorial_steps')->where('step_code', $code)->value('id')
            ?? DB::table('tutorial_steps')->insertGetId([
                'step_code' => $code,
                'sort_order' => $overrides['sort_order'] ?? 0,
                'applies_to_role' => $overrides['applies_to_role'] ?? '*',
                'is_active' => $overrides['is_active'] ?? true,
            ]);
        DB::table('tutorial_step_translations')->insert([
            'tutorial_step_id' => $id,
            'locale_code' => $locale,
            'title' => $overrides['title'] ?? 'Title',
            'description' => $overrides['description'] ?? 'Text',
        ]);
    }
}

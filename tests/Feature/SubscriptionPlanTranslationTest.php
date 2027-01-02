<?php

namespace Tests\Feature;

use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Subscriptions\SubscriptionPlanTranslation;
use App\Models\Users\User;
use App\Services\SubscriptionPlanTranslations;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SubscriptionPlanTranslationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $plan;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        DB::table('locales')->insertOrIgnore([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
        $this->plan = DB::table('subscription_plans')->insertGetId(['code' => 'BASIC', 'name' => 'Basic']);
        $this->url = "/platform/subscription-plans/{$this->plan}/translations";
    }

    public function test_save_fallback_search_remove_and_audit(): void
    {
        $this->actingAs($this->owner)->put($this->url.'/fa-AF', ['display_name' => ' پایه ', 'public_description' => ''])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('subscription_plan_translations', ['display_name' => 'پایه', 'public_description' => null]);
        $this->put($this->url.'/fa-AF', ['display_name' => 'اساسی'])->assertSessionHasNoErrors();

        $service = app(SubscriptionPlanTranslations::class);
        $plan = SubscriptionPlan::findOrFail($this->plan);
        $this->assertSame('اساسی', $service->displayName($plan, 'fa-AF'));
        $this->assertSame('Basic', $service->displayName($plan, 'en'));

        $this->get($this->url.'?q=اساس&locale=fa-AF')->assertInertia(fn (Assert $page) => $page->has('translations.data', 1));
        $this->get($this->url.'?q=nothing')->assertInertia(fn (Assert $page) => $page->has('translations.data', 0));
        $this->delete($this->url.'/fa-AF')->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('subscription_plan_translations', ['deleted_at' => null]);
        foreach (['created', 'updated', 'removed'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'subscription_plan.translation_'.$event]);
        }
    }

    public function test_the_factory_and_model_touch_only_their_own_language(): void
    {
        foreach (['fa-AF', 'ps-AF'] as $code) {
            SubscriptionPlanTranslation::factory()->create(['plan_id' => $this->plan, 'locale_code' => $code]);
        }
        $dari = SubscriptionPlanTranslation::query()->where('locale_code', 'fa-AF')->firstOrFail();
        $this->assertSame(['BASIC', 'fa-AF'], [$dari->plan->code, $dari->locale->code]);

        $dari->update(['display_name' => 'Changed']);
        $this->assertSame('Changed', $dari->refresh()->display_name);
        $this->assertDatabaseHas('subscription_plan_translations', ['locale_code' => 'ps-AF', 'display_name' => 'Synthetic plan name']);

        $dari->delete();
        $this->assertSame(['ps-AF'], SubscriptionPlanTranslation::query()->pluck('locale_code')->all());
        $this->assertSame(2, SubscriptionPlanTranslation::withTrashed()->count());
    }

    public function test_validation_permissions_and_retired_plans(): void
    {
        $this->actingAs($this->owner);
        $this->put($this->url.'/ps-AF', ['display_name' => 'اساسي'])->assertSessionHasErrors('locale_code');
        $this->put($this->url.'/fa-AF', ['display_name' => '  '])->assertSessionHasErrors('display_name');
        $this->put($this->url.'/fa-AF', ['display_name' => str_repeat('a', 181)])->assertSessionHasErrors('display_name');
        $this->put($this->url.'/zz', ['display_name' => 'Name'])->assertNotFound();
        $this->actingAs(User::factory()->create())->get($this->url)->assertForbidden();

        $this->actingAs($this->owner)->put($this->url.'/fa-AF', ['display_name' => 'پایه'])->assertSessionHasNoErrors();
        DB::table('subscription_plans')->update(['status' => 'retired']);
        $this->put($this->url.'/fa-AF', ['display_name' => 'دیگر'])->assertSessionHasErrors('display_name');
        $this->delete($this->url.'/fa-AF')->assertSessionHasErrors('display_name');
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('isRetired', true));

        $this->expectException(QueryException::class);
        DB::table('subscription_plan_translations')->delete();
    }
}

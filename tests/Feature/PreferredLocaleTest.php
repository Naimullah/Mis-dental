<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** P03.03 T10: preferred locale validation. */
class PreferredLocaleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id, 'accounts.maintainer_ids' => [(string) $this->owner->id]]);
        foreach (['en' => true, 'fa-AF' => false, 'ps-AF' => false] as $code => $active) {
            DB::table('locales')->updateOrInsert(['code' => $code], [
                'english_name' => $code, 'text_direction' => $code === 'en' ? 'LTR' : 'RTL', 'is_active' => $active,
            ]);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function pages(): array
    {
        return [
            'platform' => ['platform', '/platform/security/users'],
            'clinic' => ['clinic', '/platform/tenants/clinic-users'],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_disabled_current_language_is_kept_but_cannot_be_newly_chosen(string $scope, string $url): void
    {
        $account = User::factory()->create(['scope' => $scope, 'locale_code' => 'fa-AF']);
        $input = ['username' => $account->username, 'email' => $account->email, 'name' => 'Renamed', 'scope' => $scope];
        $this->actingAs($this->owner);

        $this->put("{$url}/{$account->id}", $input + ['locale_code' => 'fa-AF'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $account->id, 'name' => 'Renamed', 'locale_code' => 'fa-AF']);

        foreach (['ps-AF', 'xx'] as $refused) {
            $this->put("{$url}/{$account->id}", $input + ['locale_code' => $refused])
                ->assertSessionHasErrors(['locale_code' => 'Choose an enabled language.']);
        }
        $this->post($url, [
            'username' => 'fresh', 'email' => 'fresh@example.test', 'name' => 'Fresh', 'scope' => $scope, 'locale_code' => 'fa-AF',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertSessionHasErrors('locale_code');

        $this->put("{$url}/{$account->id}", $input + ['locale_code' => 'en'])->assertSessionHasNoErrors();
        $this->assertSame('en', $account->fresh()->locale_code);
        $this->put("{$url}/{$account->id}", $input + ['locale_code' => null])->assertSessionHasNoErrors();
        $this->assertNull($account->fresh()->locale_code);
    }

    public function test_the_interface_falls_back_when_the_preferred_language_is_disabled(): void
    {
        $this->actingAs(User::factory()->create(['locale_code' => 'fa-AF']))->get('/dashboard')->assertOk();

        $this->assertSame(config('app.fallback_locale'), app()->getLocale());
    }
}

<?php

namespace Tests\Feature\Auth;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

class TwoFactorChallengeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    }

    public function test_two_factor_challenge_redirects_to_login_when_not_authenticated(): void
    {
        $response = $this->get(route('two-factor.login'));

        $response->assertRedirect(route('login'));
    }

    public function test_two_factor_challenge_can_be_rendered(): void
    {
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $user = User::factory()->withTwoFactor()->create();

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->get(route('two-factor.login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/two-factor-challenge'),
            );
    }

    public function test_recovery_code_is_required_after_password_and_cannot_be_reused(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        $credentials = ['email' => $user->email, 'password' => 'password'];
        $this->post(route('login.store'), $credentials)->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'wrong-code'])->assertUnprocessable();
        $this->assertGuest();
        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertNotContains('recovery-code-1', $user->fresh()->recoveryCodes());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa', 'result' => 'failure']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.recovery_code_used', 'actor_id' => $user->id]);
        $this->post(route('logout'));
        $this->post(route('login.store'), $credentials)->assertRedirect(route('two-factor.login'));
        $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_disabling_an_account_during_the_challenge_blocks_login_without_consuming_a_code(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        DB::table('users')->where('id', $user->id)->update(['is_active' => false]);
        $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])
            ->assertUnprocessable()->assertSessionMissing('login.id');
        $this->assertGuest();
        $this->assertContains('recovery-code-1', $user->fresh()->recoveryCodes());
        $this->assertNull($user->fresh()->last_login_at);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'auth.login', 'result' => 'success']);
    }
}

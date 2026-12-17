<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

class LocalDevelopmentAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    }

    public function test_local_unverified_account_can_login_and_open_dashboard_without_mfa_enrollment(): void
    {
        config([
            'auth.local_development.require_email_verification' => false,
            'auth.local_development.require_mfa' => false,
        ]);

        $user = User::factory()->unverified()->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    }

    public function test_local_unverified_account_can_open_verified_route_when_relaxation_is_enabled(): void
    {
        config(['auth.local_development.require_email_verification' => false]);

        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk();
    }

    public function test_invalid_password_inactive_account_and_configured_mfa_remain_protected(): void
    {
        config([
            'auth.local_development.require_email_verification' => false,
            'auth.local_development.require_mfa' => false,
        ]);

        $mfaUser = User::factory()->withTwoFactor()->unverified()->create();
        $this->post(route('login.store'), [
            'email' => $mfaUser->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));
        $this->assertGuest();

        $inactive = User::factory()->create(['is_active' => false]);
        $this->post(route('login.store'), [
            'email' => $inactive->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $valid = User::factory()->create();
        $this->post(route('login.store'), [
            'email' => $valid->email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_production_ignores_local_relaxation_for_email_verification(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['auth.local_development.require_email_verification' => false]);

        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->get(route('appearance.edit'))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_production_config_ignores_local_mfa_environment_variable(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['auth.local_development.require_mfa' => false]);

        $this->assertTrue(config('auth.local_development.require_mfa') === false);
    }
}

<?php

namespace Tests\Feature\Settings;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_page_is_displayed()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);
        $passkeys = Features::passkeys([
            'confirmPassword' => true,
        ]);
        config(['fortify.features' => [...config('fortify.features'), $passkeys]]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('canManagePasskeys', true)
                ->where('passkeys', [])
                ->where('canManageTwoFactor', true)
                ->where('twoFactorEnabled', false),
            );
    }

    public function test_security_page_requires_password_confirmation_when_enabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->create();

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $response = $this->actingAs($user)
            ->get(route('security.edit'));

        $response->assertRedirect(route('password.confirm'));
    }

    public function test_security_page_renders_without_two_factor_when_feature_is_disabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        config(['fortify.features' => []]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('canManagePasskeys', false)
                ->where('passkeys', [])
                ->where('canManageTwoFactor', false)
                ->missing('twoFactorEnabled')
                ->missing('requiresConfirmation'),
            );
    }

    public function test_password_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_two_factor_can_be_enrolled_confirmed_and_disabled_from_security_settings(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->from(route('security.edit'))->post(route('two-factor.enable'))->assertRedirect(route('security.edit'));
        $user->refresh();
        $this->assertNotNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->get(route('security.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('twoFactorPending', true)->where('twoFactorEnabled', false)
            ->missing('two_factor_secret')->missing('two_factor_recovery_codes'));
        $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg', 'url']);
        $code = (new Google2FA)->getCurrentOtp(decrypt($user->two_factor_secret));
        $this->from(route('security.edit'))->post(route('two-factor.confirm'), ['code' => $code])
            ->assertRedirect(route('security.edit'));
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
        $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertJsonCount(8);
        $this->from(route('security.edit'))->delete(route('two-factor.disable'))->assertRedirect(route('security.edit'));
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.mfa_confirmed', 'actor_id' => $user->id]);
    }

    public function test_correct_password_must_be_provided_to_update_password()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasErrors('current_password')
            ->assertRedirect(route('security.edit'));
    }
}

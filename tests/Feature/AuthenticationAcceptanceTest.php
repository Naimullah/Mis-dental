<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** P03.03 T05: platform and clinic authentication. */
class AuthenticationAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_clinic_account_signs_in_by_email_in_any_case_and_reaches_the_dashboard(): void
    {
        $user = User::factory()->create(['scope' => 'clinic', 'email' => 'staff@example.test']);

        $this->post(route('login.store'), ['email' => ' Staff@Example.TEST ', 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_remember_me_sets_a_recaller_cookie_only_when_asked(): void
    {
        $user = User::factory()->create();
        $recaller = Auth::guard('web')->getRecallerName();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertCookieMissing($recaller);
        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => 'on'])
            ->assertCookie($recaller);
    }

    public function test_sign_in_and_sign_out_rotate_the_session_and_token_and_are_audited(): void
    {
        $user = User::factory()->create();
        $this->get(route('login'));
        [$id, $token] = [session()->getId(), session()->token()];

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $signedIn = session()->getId();
        $this->assertNotSame($id, $signedIn);

        $this->post(route('logout'));
        $this->assertGuest();
        $this->assertNotSame($signedIn, session()->getId());
        $this->assertNotSame($token, session()->token());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.logout', 'result' => 'success', 'actor_id' => $user->id, 'entity_id' => (string) $user->id,
        ]);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_five_real_failures_throttle_the_sixth_attempt(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $attempt) {
            $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        }

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_reset_link_requests_answer_alike_for_known_unknown_inactive_and_repeated_addresses(): void
    {
        Notification::fake();
        $active = User::factory()->create();
        $inactive = User::factory()->create(['is_active' => false]);

        $answers = [];
        foreach ([$active->email, 'nobody@example.test', $inactive->email, $active->email] as $email) {
            $response = $this->from(route('password.request'))->post(route('password.email'), ['email' => $email]);
            $response->assertRedirect(route('password.request'))->assertSessionHasNoErrors();
            $answers[] = session('status');
            $this->assertSame($email === '' ? null : __('passwords.sent'), session('status'));
        }

        $this->assertCount(1, array_unique($answers));
        Notification::assertSentToTimes($active, ResetPassword::class, 1);
        Notification::assertNotSentTo($inactive, ResetPassword::class);
        $this->postJson(route('password.email'), ['email' => 'nobody@example.test'])->assertOk();
    }

    public function test_sign_in_failure_is_translated(): void
    {
        foreach (['fa-AF', 'ps-AF', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertNotSame('auth.failed', __('auth.failed'));
            $this->assertSame($locale === 'en', __('auth.failed') === 'These credentials do not match our records.');
        }
    }
}

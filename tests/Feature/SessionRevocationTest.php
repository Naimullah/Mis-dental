<?php

namespace Tests\Feature;

use App\Models\Users\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Tests\TestCase;

/** P03.03 T04: session revocation. */
class SessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'N3w-Passw0rd!-example';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['session.driver' => 'database']);
    }

    public function test_a_password_change_keeps_this_session_and_ends_the_others(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-token']);
        $other = User::factory()->create();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $current = session()->getId();
        $this->storeSession('second-device', $user);
        $this->storeSession('third-device', $user);
        $this->storeSession('someone-else', $other);

        $this->withCookie(config('session.cookie'), $current)->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors();

        $this->assertSame([$current], DB::table('sessions')->where('user_id', $user->id)->pluck('id')->all());
        $this->assertDatabaseHas('sessions', ['id' => 'someone-else']);
        $this->assertNotSame('old-token', $user->fresh()->remember_token);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_rejected_password_change_revokes_nothing(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-token']);
        $this->storeSession('second-device', $user);

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'wrong',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasErrors('current_password');

        $this->assertDatabaseHas('sessions', ['id' => 'second-device']);
        $this->assertSame('old-token', $user->fresh()->remember_token);
    }

    public function test_a_password_reset_ends_every_session(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-token']);
        $this->storeSession('first-device', $user);
        $this->storeSession('second-device', $user);

        $this->post(route('password.update'), [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertNotSame('old-token', $user->fresh()->remember_token);
    }

    public function test_reactivation_does_not_restore_earlier_sessions(): void
    {
        $owner = User::factory()->create();
        $account = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id, 'accounts.maintainer_ids' => [(string) $owner->id]]);
        $this->storeSession('first-device', $account);
        $this->storeSession('second-device', $account);

        foreach ([false, true] as $active) {
            $this->actingAs($owner)->patch("/platform/security/users/{$account->id}/status", ['is_active' => $active])
                ->assertSessionHasNoErrors();
        }

        $this->assertDatabaseMissing('sessions', ['user_id' => $account->id]);
    }

    public function test_other_session_drivers_are_refused_outside_testing(): void
    {
        config(['session.driver' => 'file']);
        $this->app->detectEnvironment(fn () => 'production');

        try {
            (new AppServiceProvider($this->app))->boot();
            $this->fail('A non-database session driver was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SESSION_DRIVER', $exception->getMessage());
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    private function storeSession(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp,
        ]);
    }
}

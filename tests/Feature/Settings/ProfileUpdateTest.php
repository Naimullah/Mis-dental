<?php

namespace Tests\Feature\Settings;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_preferences_follow_the_interface_locale_and_direction(): void
    {
        $user = User::factory()->create();

        foreach (['en' => 'ltr', 'fa-AF' => 'rtl', 'ps-AF' => 'rtl'] as $locale => $direction) {
            DB::table('locales')->updateOrInsert(['code' => $locale], [
                'english_name' => $locale,
                'text_direction' => strtoupper($direction),
                'is_active' => true,
                'default_calendar_code' => 'persian',
                'default_numbering_system_code' => 'arabext',
            ]);

            $this->actingAs($user)->withSession(['locale' => $locale])->get(route('profile.edit'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('settings/profile')
                    ->where('locale', $locale)
                    ->where('direction', $direction)
                    ->where('preferences.preferred_calendar_code', null)
                    ->where('presentationDefaults.calendar', 'persian')
                    ->where('presentationDefaults.numberingSystem', 'arabext'));
        }
    }

    public function test_preference_migration_preserves_existing_account_and_scope_guard(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/users/2026_12_03_030000_add_user_presentation_preferences.php');
        $migration->down();

        $user = User::factory()->create();
        $before = $user->refresh()->getRawOriginal();
        $triggers = DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' ORDER BY name");

        $migration->up();

        $this->assertSame($before, array_intersect_key($user->refresh()->getRawOriginal(), $before));
        $preferences = ['preferred_calendar_code', 'preferred_numbering_system_code', 'preferred_time_zone'];
        $this->assertTrue(Schema::hasColumns('users', $preferences));
        $this->assertSame(array_fill_keys($preferences, null), $user->only($preferences));
        $this->assertEquals($triggers, DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' ORDER BY name"));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_presentation_preferences_are_optional_and_only_update_the_signed_in_account(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $user = User::factory()->create();
        $other = User::factory()->create();
        $profile = $user->only(['name', 'email']);
        $preferences = [
            'preferred_calendar_code' => 'persian',
            'preferred_numbering_system_code' => 'arabext',
            'preferred_time_zone' => 'Asia/Kabul',
        ];

        $this->patch(route('profile.update'), $profile + $preferences)->assertRedirect(route('login'));
        $this->actingAs($user)->patch(route('profile.update'), $profile + $preferences + ['id' => $other->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($preferences, $user->refresh()->only(array_keys($preferences)));
        $defaults = array_fill_keys(array_keys($preferences), null);
        $this->assertSame($defaults, $other->refresh()->only(array_keys($preferences)));

        $this->patch(route('profile.update'), $profile)->assertSessionHasNoErrors();
        $this->patch(route('profile.update'), $profile + array_fill_keys(array_keys($preferences), 'invalid'))
            ->assertSessionHasErrors(array_keys($preferences));
        $this->assertSame($preferences, $user->refresh()->only(array_keys($preferences)));
        $this->patch(route('profile.update'), $profile + $defaults)->assertSessionHasNoErrors();
        $this->assertSame($defaults, $user->refresh()->only(array_keys($preferences)));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_is_stored_in_lowercase_so_the_user_can_still_log_in()
    {
        $user = User::factory()->create();

        $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'Test@Example.com',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('test@example.com', $user->refresh()->email);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => 'Test@Example.com',
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_email_must_be_unique_regardless_of_case()
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'Taken@Example.com',
            ]);

        $response
            ->assertSessionHasErrors('email')
            ->assertRedirect(route('profile.edit'));
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_closing_an_account_revokes_its_credentials_and_database_sessions(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        $other = User::factory()->create();
        $this->createSession('closure-first-device', $user);
        $this->createSession('closure-second-device', $user);
        $this->createSession('closure-unrelated-device', $other);
        $broker = Password::broker();
        $resetToken = $broker->createToken($user);
        $otherResetToken = $broker->createToken($other);
        DB::table('passkeys')->insert([
            ['user_id' => $user->id, 'name' => 'Closing account', 'credential_id' => 'closure-key', 'credential' => '{}'],
            ['user_id' => $other->id, 'name' => 'Other account', 'credential_id' => 'other-key', 'credential' => '{}'],
        ]);
        $this->assertTrue($broker->tokenExists($user, $resetToken));

        $this->actingAs($user)
            ->delete(route('profile.destroy'), [
                'password' => 'password',
                'user_id' => $other->id,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertNull($user->fresh()->remember_token);
        $this->assertTrue($other->fresh()->is_active);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'closure-unrelated-device', 'user_id' => $other->id]);
        $this->assertDatabaseMissing('passkeys', ['user_id' => $user->id]);
        $this->assertDatabaseHas('passkeys', ['credential_id' => 'other-key']);
        $this->assertFalse($broker->tokenExists($user, $resetToken));
        $this->assertTrue($broker->tokenExists($other, $otherResetToken));

        $guard = Auth::guard('web');
        $this->assertNull($guard->getProvider()->retrieveByToken($user->id, 'old-remember-token'));
        app('auth')->forgetGuards();
        $this->withSession([$guard->getName() => $user->id])->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_correct_password_must_be_provided_to_close_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrors(['password' => 'The password you entered is incorrect.'])
            ->assertRedirect(route('profile.edit'));

        $this->assertTrue($user->fresh()->is_active);
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'user.account_closed']);
    }

    public function test_account_closure_preserves_tutorial_and_signed_audit_history(): void
    {
        $user = User::factory()->create();
        \App\Models\Tutorials\TutorialStep::factory()->create(['step_code' => 'profile.setup']);
        $progress = ['user_id' => $user->id, 'step_code' => 'profile.setup'];
        DB::table('tutorial_progress')->insert($progress + ['completed_at' => now()]);
        $trail = app(AuditTrail::class);
        $earlierId = $trail->record('user.profile_updated', 'user', $user->id, $user);

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertDatabaseHas('tutorial_progress', $progress);
        $this->assertTrue($trail->verify(AuditLog::findOrFail($earlierId)));
        $closure = AuditLog::query()->where('action', 'user.account_closed')->sole();
        $this->assertSame($user->id, (int) $closure->actor_id);
        $this->assertSame((string) $user->id, $closure->entity_id);
        $this->assertSame('user', $closure->entity_type);
        $this->assertSame('success', $closure->result);
        $this->assertNotNull($closure->occurred_at);
        $this->assertTrue($trail->verify($closure));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'user.deleted', 'entity_id' => (string) $user->id]);
    }

    public function test_account_closure_preserves_role_assignments_and_assigner_attribution(): void
    {
        $assignee = User::factory()->create();
        $assigner = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'code' => 'test_account_role', 'name' => 'Test account role', 'scope' => 'platform', 'is_system' => false,
        ]);
        $assignment = ['user_id' => $assignee->id, 'role_id' => $role, 'assigned_by' => $assigner->id];
        DB::table('user_roles')->insert($assignment + ['assigned_at' => now()]);

        foreach ([$assignee, $assigner] as $user) {
            $this->actingAs($user)->deleteJson(route('profile.destroy'), ['password' => 'password'])
                ->assertRedirect(route('home'));
            $this->assertFalse($user->fresh()->is_active);
        }

        $this->assertDatabaseHas('user_roles', $assignment);
    }

    public function test_guest_and_platform_owner_cannot_close_an_account(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);

        $this->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect(route('login'));
        $this->actingAs($owner)->deleteJson(route('profile.destroy'), ['password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue($owner->fresh()->is_active);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'user.account_closed']);
    }

    public function test_account_closure_password_error_uses_the_interface_locale(): void
    {
        $user = User::factory()->create();
        foreach ([
            'en' => ['English', 'LTR', 'The password you entered is incorrect.'],
            'fa-AF' => ['Dari', 'RTL', 'رمز عبور واردشده نادرست است.'],
            'ps-AF' => ['Pashto', 'RTL', 'هغه پټنوم چې تاسو لیکلی ناسم دی.'],
        ] as $locale => [$name, $direction, $message]) {
            DB::table('locales')->insert([
                'code' => $locale, 'english_name' => $name, 'text_direction' => $direction, 'is_active' => true,
            ]);
            $this->actingAs($user)->withSession(['locale' => $locale])
                ->deleteJson(route('profile.destroy'), ['password' => 'wrong-password'])
                ->assertUnprocessable()->assertJsonValidationErrors(['password' => $message]);
        }
        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_account_closure_rolls_back_when_audit_recording_fails(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create(['remember_token' => 'original-remember-token']);
        $this->createSession('closure-rollback-session', $user);
        $broker = Password::broker();
        $resetToken = $broker->createToken($user);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER reject_closure_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'user.account_closed'
            BEGIN SELECT RAISE(ABORT, 'Account closure audit unavailable'); END
            SQL);

        $this->actingAs($user)->deleteJson(route('profile.destroy'), ['password' => 'password'])
            ->assertServerError();

        $this->assertTrue($user->fresh()->is_active);
        $this->assertSame('original-remember-token', $user->fresh()->remember_token);
        $this->assertDatabaseHas('sessions', ['id' => 'closure-rollback-session', 'user_id' => $user->id]);
        $this->assertTrue($broker->tokenExists($user, $resetToken));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'user.account_closed']);
    }

    private function createSession(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp,
        ]);
    }

    public function test_an_existing_session_cannot_access_settings_after_deactivation(): void
    {
        $user = User::factory()->create();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($user);

        DB::table('users')->where('id', $user->id)->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();

        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}

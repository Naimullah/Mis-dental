<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** P03.03 T08: password security. */
class PasswordSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_passwords_beyond_what_bcrypt_reads_are_refused(): void
    {
        $user = User::factory()->create();

        foreach ([str_repeat('a', 72) => true, str_repeat('a', 73) => false, str_repeat('ر', 36) => true, str_repeat('ر', 37) => false] as $password => $valid) {
            $response = $this->actingAs($user->fresh())->put(route('user-password.update'), [
                'current_password' => 'password', 'password' => (string) $password, 'password_confirmation' => (string) $password,
            ]);
            $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('password');
            $user->forceFill(['password' => 'password'])->save();
            $this->flushSession();
        }
    }

    public function test_a_deployed_environment_that_is_not_production_gets_the_strong_policy(): void
    {
        $this->app->detectEnvironment(fn () => 'staging');
        $weak = Validator::make(['password' => 'password'], ['password' => Password::default()])->fails();
        $strong = Validator::make(['password' => 'Str0ng-Passw0rd!'], ['password' => Password::default()])->passes();
        $this->app->detectEnvironment(fn () => 'testing');

        $this->assertTrue($weak);
        $this->assertTrue($strong);
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function limitedRoutes(): array
    {
        return [
            'account closure' => ['delete', 'profile.destroy', ['password' => 'wrong']],
            'password confirmation' => ['post', 'password.confirm.store', ['password' => 'wrong']],
        ];
    }

    #[DataProvider('limitedRoutes')]
    public function test_current_password_guessing_is_limited(string $method, string $route, array $input): void
    {
        $this->actingAs(User::factory()->create());

        foreach (range(1, 6) as $attempt) {
            $this->{$method}(route($route), $input)->assertSessionHasErrors('password');
        }

        $this->{$method}(route($route), $input)->assertTooManyRequests();
    }

    public function test_reset_submissions_are_limited(): void
    {
        $input = ['token' => 'bad', 'email' => 'nobody@example.test', 'password' => 'whatever-1', 'password_confirmation' => 'whatever-1'];

        foreach (range(1, 6) as $attempt) {
            $this->post(route('password.update'), $input)->assertSessionHasErrors('email');
        }

        $this->post(route('password.update'), $input)->assertTooManyRequests();
    }

    public function test_password_messages_are_translated(): void
    {
        foreach (['fa-AF', 'ps-AF'] as $locale) {
            app()->setLocale($locale);
            $message = Validator::make(['password' => 'a', 'password_confirmation' => 'b'], ['password' => ['confirmed', Password::min(12)]])
                ->errors()->all();

            $this->assertCount(2, $message);
            foreach ($message as $line) {
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', $line);
            }
        }
    }
}

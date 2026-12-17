<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** P03.03 T07: username and email validation. */
class AccountIdentifierValidationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/users';

    private User $maintainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maintainer = User::factory()->create();
        config(['accounts.maintainer_ids' => [(string) $this->maintainer->id]]);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function identifiers(): array
    {
        $email = fn (int $length): string => str_repeat('a', 64).'@'.implode('.', str_split(str_repeat('b', $length - 69), 60)).'.com';

        return [
            'one character username' => ['username', 'a', true],
            '64 character username' => ['username', str_repeat('a', 64), true],
            '65 character username' => ['username', str_repeat('a', 65), false],
            'username starting with a dot' => ['username', '.abc', false],
            'username with a space' => ['username', 'a b', false],
            'username shaped like an email' => ['username', 'a@b.com', false],
            'non-Latin username' => ['username', 'زهرا', false],
            'email without a domain' => ['email', 'plain', false],
            'overlong email' => ['email', $email(256), false],
        ];
    }

    #[DataProvider('identifiers')]
    public function test_boundaries(string $field, string $value, bool $valid): void
    {
        $response = $this->actingAs($this->maintainer)->post(self::URL, array_replace($this->input(), [$field => $value]));

        $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors($field);
        $this->assertSame($valid ? 2 : 1, User::query()->count());
    }

    public function test_messages_follow_the_interface_language(): void
    {
        foreach (['fa-AF', 'ps-AF'] as $locale) {
            app()->setLocale($locale);
            foreach (['Enter a valid email address.', 'The :attribute has already been taken.', 'The text must not contain control characters.'] as $key) {
                $this->assertNotSame($key, __($key));
            }
        }
    }

    public function test_a_duplicate_taken_during_a_profile_update_is_a_validation_error(): void
    {
        $user = User::factory()->create();
        $original = $user->email;
        $rival = User::factory()->make(['email' => 'raced@example.test']);
        User::updating(function () use ($rival): void {
            DB::table('users')->insert([
                'name' => 'Rival', 'username' => 'rival', 'email' => $rival->email, 'password' => 'x',
            ]);
        });

        $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => $rival->email])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => $original]);
    }

    public function test_the_profile_name_is_normalized_and_refuses_hidden_direction_characters(): void
    {
        $user = User::factory()->create(['name' => 'Before']);

        $this->actingAs($user)->patch(route('profile.update'), ['name' => "Bad\u{202E}name", 'email' => $user->email])
            ->assertSessionHasErrors('name');
        $this->assertSame('Before', $user->fresh()->name);

        $this->patch(route('profile.update'), ['name' => '  زهرا  ', 'email' => $user->email])->assertSessionHasNoErrors();
        $this->assertSame('زهرا', $user->fresh()->name);
    }

    /** @return array<string, string> */
    private function input(): array
    {
        return [
            'username' => 'new.user', 'name' => 'New User', 'email' => 'new@example.test', 'scope' => 'platform',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ];
    }
}

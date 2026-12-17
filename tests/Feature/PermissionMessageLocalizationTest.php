<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\CustomPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** P03.01: the permission form's messages are in the reader's language. */
class PermissionMessageLocalizationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->actor = User::factory()->create();
        config(['permissions.definition_maintainer_ids' => [(string) $this->actor->id]]);
    }

    /** @return array<string, array{string}> */
    public static function locales(): array
    {
        return ['English' => ['en'], 'Dari' => ['fa-AF'], 'Pashto' => ['ps-AF']];
    }

    #[DataProvider('locales')]
    public function test_every_form_message_is_translated(string $locale): void
    {
        app()->setLocale($locale);
        $valid = ['code' => 'custom.example', 'description' => 'Example', 'sensitivity' => 'low'];
        app(CustomPermissions::class)->save($this->actor, new Permission, $valid);
        $stored = Permission::query()->where('code', 'custom.example')->sole();

        $messages = [
            ...$this->errors(new Permission, []),
            ...$this->errors(new Permission, ['code' => 'platform.x', 'description' => str_repeat('a', 256), 'sensitivity' => 'extreme']),
            ...$this->errors(new Permission, ['id' => 5, 'code' => ['x'], 'description' => ['x'], 'sensitivity' => 'low']),
            ...$this->errors(new Permission, $valid),
            ...$this->errors($stored, ['code' => 'custom.other', 'description' => "Bad\u{202E}", 'sensitivity' => 'low']),
        ];

        $this->assertGreaterThanOrEqual(11, count($messages));
        foreach ($messages as $message) {
            $this->assertStringNotContainsString('validation.', $message);
            $this->assertStringNotContainsString(':attribute', $message);
            $this->assertStringNotContainsString(':max', $message);
            if ($locale !== 'en') {
                // Dari and Pashto use Arabic script; an untranslated message has none.
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message);
            }
        }
        $this->assertSame(1, Permission::query()->count());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    private function errors(Permission $permission, array $input): array
    {
        try {
            app(CustomPermissions::class)->save($this->actor, $permission->exists ? $permission->fresh() : new Permission, $input);
        } catch (ValidationException $exception) {
            return array_merge(...array_values($exception->errors()));
        }
        $this->fail('Invalid input was accepted: '.json_encode($input));
    }
}

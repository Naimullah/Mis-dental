<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_reseeding_preserves_the_existing_account(): void
    {
        $this->seed();
        $user = User::where('username', 'testuser')->sole();
        $user->forceFill(['name' => 'Changed name'])->save();
        $before = $user->refresh()->getAttributes();

        $this->seed();

        $this->assertDatabaseCount('users', 1);
        $this->assertSame($before, $user->refresh()->getAttributes());
    }

    public function test_either_unique_value_prevents_a_duplicate_insert(): void
    {
        $user = User::factory()->create(['email' => 'test@example.com']);
        $this->seed();
        $user->forceFill(['username' => 'testuser', 'email' => 'changed@example.com'])->save();
        $this->seed();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'changed@example.com']);
    }
}

<?php

namespace Database\Seeders;

use App\Models\Users\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Administrator bootstrap is opt-in. Run the individual seeders after catalog sync and clinic onboarding.
        $username = 'testuser';
        $email = 'test@example.com';

        if (User::query()->where('username', $username)->orWhere('email', $email)->exists()) {
            return;
        }

        User::factory()->create([
            'name' => 'Test User',
            'username' => $username,
            'email' => $email,
        ]);
    }
}

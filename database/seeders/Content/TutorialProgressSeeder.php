<?php

namespace Database\Seeders\Content;

use App\Models\Users\User;
use App\Services\Tutorials\TutorialProgressService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class TutorialProgressSeeder extends Seeder
{
    /** A disposable checklist only. Never assign completion to a real account. */
    public function run(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException('Use disposable SQLite for tutorial fixtures.');
        }
        DB::transaction(function (): void {
            $this->call(PlatformContentSeeder::class);
            $user = User::firstWhere('email', 'tutorial-demo@example.test')
                ?? User::factory()->create(['email' => 'tutorial-demo@example.test']);
            app(TutorialProgressService::class)->complete($user, 'welcome');

        });
    }
}

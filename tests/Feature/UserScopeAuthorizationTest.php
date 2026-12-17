<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** P03.03 T06: configured lists and switches never give platform authority across scope or state. */
class UserScopeAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{array<string, mixed>}> */
    public static function ineligibleAccounts(): array
    {
        return [
            'clinic account' => [['scope' => 'clinic']],
            'inactive platform account' => [['scope' => 'platform', 'is_active' => false]],
        ];
    }

    #[DataProvider('ineligibleAccounts')]
    public function test_every_ability_is_refused_even_when_listed_everywhere(array $attributes): void
    {
        $user = User::factory()->create($attributes);
        $this->listEverywhere($user);

        $abilities = array_keys(Gate::abilities());
        $allowed = array_values(array_filter($abilities, fn (string $ability): bool => Gate::forUser($user)->allows($ability)));

        $this->assertGreaterThan(80, count($abilities));
        $this->assertSame([], $allowed);
    }

    public function test_an_active_listed_platform_viewer_keeps_catalog_access(): void
    {
        $user = User::factory()->create();
        config(['permissions.viewer_ids' => [(string) $user->id]]);

        $this->assertTrue(Gate::forUser($user)->allows(Permission::VIEW_CATALOG));
    }

    public function test_a_platform_account_has_no_branch_access(): void
    {
        $user = User::factory()->create();
        $this->ensureClinic(50);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'ONE', 'name' => 'One']);
        Route::middleware(['web', 'auth', 'branch.permission:clinic.schedule.view'])
            ->get('/test/clinics/{clinic}/branches/{branch}', fn () => 'ok');

        $this->actingAs($user)->get("/test/clinics/50/branches/{$branch}")->assertForbidden();
    }

    private function listEverywhere(User $user): void
    {
        $ids = [(string) $user->id];
        config([
            'role-permissions.owner_user_id' => $user->id,
            'accounts.maintainer_ids' => $ids,
            'roles.maintainer_ids' => $ids,
            'permissions.viewer_ids' => $ids,
            'permissions.translation_maintainer_ids' => $ids,
            'permissions.definition_maintainer_ids' => $ids,
            'master_data.open_access' => true,
        ]);
    }
}

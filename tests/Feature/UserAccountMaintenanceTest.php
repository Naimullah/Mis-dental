<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserAccountMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function pages(): array
    {
        return [
            'platform' => ['platform', '/platform/security/users'],
            'clinic' => ['clinic', '/platform/tenants/clinic-users'],
        ];
    }

    #[DataProvider('pages')]
    public function test_access_is_denied_by_default(string $scope, string $url): void
    {
        $this->withoutVite();
        $account = User::factory()->create(['scope' => $scope]);

        $this->actingAs(User::factory()->create())->get($url)->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
        $this->post($url, [])->assertForbidden();
        $this->put("{$url}/{$account->id}", ['name' => 'x'])->assertForbidden();
        $this->patch("{$url}/{$account->id}/status", ['is_active' => false])->assertForbidden();
        $this->assertTrue($account->fresh()->is_active);
        $this->assertFalse($account->can('create', [User::class, $scope]));
    }

    #[DataProvider('pages')]
    public function test_changes_are_audited_with_values_but_no_addresses_or_passwords(string $scope, string $url): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id, 'accounts.maintainer_ids' => [(string) $owner->id]]);
        $this->actingAs($owner)->post($url, [
            'username' => 'audited', 'name' => 'Before', 'email' => 'first@example.test', 'scope' => $scope,
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertSessionHasNoErrors();
        $account = User::query()->where('username', 'audited')->sole();

        $this->put("{$url}/{$account->id}", [
            'username' => 'audited', 'name' => 'After', 'email' => 'second@example.test', 'scope' => $scope,
        ])->assertSessionHasNoErrors();
        $this->patch("{$url}/{$account->id}/status", ['is_active' => false])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('audit_log_changes', ['field' => 'name', 'old_value' => null, 'new_value' => 'Before']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'name', 'old_value' => 'Before', 'new_value' => 'After']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'is_active', 'old_value' => '1', 'new_value' => '0']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'email', 'new_value' => '[changed]']);
        $this->assertFalse($account->fresh()->is_active);
        $this->patch("{$url}/{$account->id}/status", ['is_active' => true])->assertSessionHasNoErrors();
        $this->assertTrue($account->fresh()->is_active);

        $trail = app(AuditTrail::class);
        foreach (['user.deactivated' => ['1', '0'], 'user.activated' => ['0', '1']] as $action => [$before, $after]) {
            $event = AuditLog::query()->where('action', $action)
                ->where('entity_type', 'user')->where('entity_id', (string) $account->id)->sole();
            $this->assertTrue($trail->verify($event));
            $change = DB::table('audit_log_changes')->where('audit_log_id', $event->id)
                ->where('field', 'is_active')->sole();
            $this->assertSame([$before, $after], [$change->old_value, $change->new_value]);
            $this->assertTrue($trail->verifyChange((array) $change));
        }

        $stored = DB::table('audit_log_changes')->get()->toJson();
        foreach (['example.test', 'example-password', $account->fresh()->password] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }
}

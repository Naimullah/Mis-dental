<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** P03.03 T03: administrative activation and deactivation. */
class AccountStatusTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = '/platform/security/users';

    private const CLINIC = '/platform/tenants/clinic-users';

    private User $owner;

    private User $maintainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->owner = User::factory()->create();
        $this->maintainer = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id,
            'accounts.maintainer_ids' => [(string) $this->maintainer->id, (string) $this->owner->id]]);
    }

    public function test_reactivation_restores_sign_in_but_not_an_earlier_reset_link(): void
    {
        $account = User::factory()->create();
        $token = Password::broker()->createToken($account);

        $this->changeStatus($this->maintainer, $account, false)->assertSessionHasNoErrors();
        $this->changeStatus($this->maintainer, $account, true)->assertSessionHasNoErrors();
        $this->assertFalse(Password::broker()->tokenExists($account->fresh(), $token));

        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => $account->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($account);
    }

    public function test_a_deactivated_clinic_account_cannot_sign_in_until_reactivated(): void
    {
        $account = User::factory()->create(['scope' => 'clinic']);

        $this->actingAs($this->owner)->patch(self::CLINIC."/{$account->id}/status", ['is_active' => false])
            ->assertSessionHasNoErrors();
        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => $account->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($this->owner)->patch(self::CLINIC."/{$account->id}/status", ['is_active' => true])
            ->assertSessionHasNoErrors();
        $this->post(route('logout'));
        $this->post(route('login.store'), ['email' => $account->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($account);
    }

    public function test_only_the_owner_can_change_the_owner_account(): void
    {
        $this->changeStatus($this->maintainer, $this->owner, false)->assertForbidden();
        $this->assertTrue($this->owner->fresh()->is_active);
    }

    #[DataProvider('statusChanges')]
    public function test_only_the_owner_can_change_a_privileged_account(bool $active): void
    {
        $target = User::factory()->create(['is_active' => ! $active]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'status_probe', 'name' => 'Status probe', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('user_roles')->insert(['user_id' => $target->id, 'role_id' => $role, 'assigned_at' => now()]);

        $this->changeStatus($this->maintainer, $target, $active)->assertSessionHasErrors([
            'is_active' => 'Only the platform owner can change the status of a privileged account.',
        ]);
        $this->assertSame(! $active, $target->fresh()->is_active);

        $this->changeStatus($this->owner, $target, $active)->assertSessionHasNoErrors();
        $this->assertSame($active, $target->fresh()->is_active);
    }

    /** @return array<string, array{bool}> */
    public static function statusChanges(): array
    {
        return ['deactivate' => [false], 'activate' => [true]];
    }

    public function test_only_the_owner_can_reactivate_a_closed_account(): void
    {
        $account = User::factory()->create();
        $this->actingAs($account)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');

        $this->changeStatus($this->maintainer, $account, true)->assertSessionHasErrors([
            'is_active' => 'Only the platform owner can reactivate an account that its holder closed.',
        ]);
        $this->assertFalse($account->fresh()->is_active);

        $this->changeStatus($this->owner, $account, true)->assertSessionHasNoErrors();
        $this->assertTrue($account->fresh()->is_active);

        // Once the owner has reactivated it, later changes are ordinary maintenance.
        $this->travel(1)->seconds();
        $this->changeStatus($this->maintainer, $account, false)->assertSessionHasNoErrors();
        $this->changeStatus($this->maintainer, $account, true)->assertSessionHasNoErrors();
        $this->assertTrue($account->fresh()->is_active);
    }

    private function changeStatus(User $actor, User $account, bool $active)
    {
        app('auth')->forgetGuards();

        return $this->actingAs($actor)->patch(self::PLATFORM."/{$account->id}/status", ['is_active' => $active]);
    }
}

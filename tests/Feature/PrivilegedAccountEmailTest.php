<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** A maintainer must not be able to take over a privileged account through its email. */
class PrivilegedAccountEmailTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/users';

    private User $owner;

    private User $maintainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->maintainer = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id,
            'accounts.maintainer_ids' => [(string) $this->maintainer->id, (string) $this->owner->id]]);
    }

    public function test_a_maintainer_cannot_change_the_email_of_an_account_with_a_role(): void
    {
        $target = $this->withPlatformRole(User::factory()->create(['email' => 'target@example.test']));

        $this->actingAs($this->maintainer)->put($this->url($target), $this->input($target, ['email' => 'taken@example.test', 'name' => 'Changed']))
            ->assertSessionHasErrors('email');

        $this->assertSame('target@example.test', $target->refresh()->email);
        $this->assertNotSame('Changed', $target->name);
        $this->assertNotNull($target->email_verified_at);
        $log = AuditLog::query()->where('action', 'user.email_change_refused')->sole();
        $this->assertSame([$this->maintainer->id, (string) $target->id, 'failure'], [(int) $log->actor_id, $log->entity_id, $log->result]);
    }

    public function test_other_details_of_a_privileged_account_can_still_be_edited(): void
    {
        $target = $this->withPlatformRole(User::factory()->create(['email' => 'Target@example.test']));

        $this->actingAs($this->maintainer)->put($this->url($target), $this->input($target, ['name' => 'Renamed']))
            ->assertSessionHasNoErrors();

        $this->assertSame(['Renamed', 'Target@example.test'], [$target->refresh()->name, $target->email]);
        $this->assertNotNull($target->email_verified_at);
    }

    public function test_the_owner_the_holder_and_ordinary_accounts_are_not_restricted(): void
    {
        $target = $this->withPlatformRole(User::factory()->create());
        $this->actingAs($this->owner)->put($this->url($target), $this->input($target, ['email' => 'by-owner@example.test']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('by-owner@example.test', $target->refresh()->email);

        $this->actingAs($this->maintainer)->put($this->url($this->maintainer), $this->input($this->maintainer, ['email' => 'own@example.test']))
            ->assertSessionHasNoErrors();

        $ordinary = User::factory()->create();
        $this->put($this->url($ordinary), $this->input($ordinary, ['email' => 'ordinary@example.test']))->assertSessionHasNoErrors();
        $this->assertSame('ordinary@example.test', $ordinary->refresh()->email);
    }

    public function test_accounts_named_in_any_access_list_are_privileged(): void
    {
        $this->actingAs($this->maintainer);
        foreach (['accounts.maintainer_ids', 'roles.maintainer_ids', 'permissions.viewer_ids',
            'permissions.translation_maintainer_ids', 'permissions.definition_maintainer_ids'] as $list) {
            $target = User::factory()->create();
            config([$list => [(string) $target->id, ...($list === 'accounts.maintainer_ids' ? [(string) $this->maintainer->id] : [])]]);

            $this->put($this->url($target), $this->input($target, ['email' => "taken{$target->id}@example.test"]))
                ->assertSessionHasErrors('email');
        }
    }

    public function test_a_clinic_user_with_a_branch_role_is_protected(): void
    {
        $this->ensureClinic(50);
        $target = User::factory()->create(['scope' => 'clinic']);
        $branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id')
            ?? DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main']);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'user_id' => $target->id, 'clinic_id' => 50, 'branch_id' => $branch, 'status' => 'active', 'starts_at' => now(),
        ]);
        $role = DB::table('roles')->insertGetId(['code' => 'branch_probe', 'name' => 'Branch probe', 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        $url = "/platform/tenants/clinic-users/{$target->id}";
        $input = ['username' => $target->username, 'name' => $target->name, 'email' => 'taken@example.test'];

        // A membership alone is not privileged; the branch role is.
        $this->actingAs($this->owner);
        config(['accounts.maintainer_ids' => []]);
        $maintainer = $this->withPermission(User::factory()->create(), 'platform.clinic_users.manage');
        $this->actingAs($maintainer)->put($url, [...$input, 'email' => 'first@example.test'])->assertSessionHasNoErrors();

        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->owner->id, 'assigned_at' => now()]);
        $this->put($url, $input)->assertSessionHasErrors('email');
        $this->assertSame('first@example.test', $target->refresh()->email);
        $this->get('/platform/tenants/clinic-users')->assertInertia(fn (Assert $page) => $page->where('accounts.data.0.email_locked', true));
    }

    public function test_the_list_marks_which_emails_the_viewer_cannot_change(): void
    {
        $target = $this->withPlatformRole(User::factory()->create(['name' => 'Zzz target']));

        $this->actingAs($this->maintainer)->get(self::URL.'?q=Zzz')
            ->assertInertia(fn (Assert $page) => $page->where('accounts.data.0.email_locked', true));
        $this->actingAs($this->owner);
        config(['accounts.maintainer_ids' => [(string) $this->owner->id]]);
        $this->get(self::URL.'?q=Zzz')->assertInertia(fn (Assert $page) => $page->where('accounts.data.0.email_locked', false));
        $this->assertModelExists($target);
    }

    private function url(User $user): string
    {
        return self::URL.'/'.$user->id;
    }

    /**
     * @param  array<string, string>  $changes
     * @return array<string, string>
     */
    private function input(User $user, array $changes): array
    {
        return array_replace(['username' => $user->refresh()->username, 'name' => $user->name, 'email' => $user->email, 'scope' => $user->scope], $changes);
    }

    private function withPlatformRole(User $user): User
    {
        $role = DB::table('roles')->insertGetId(['code' => 'probe_'.$user->id, 'name' => 'Probe '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);

        return $user;
    }

    private function withPermission(User $user, string $code): User
    {
        app(PermissionCatalog::class)->sync(true);
        $this->withPlatformRole($user);
        $role = DB::table('user_roles')->where('user_id', $user->id)->value('role_id');
        foreach ([$code, 'platform.clinic_users.view'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $permission)->value('id')]);
        }

        return $user;
    }
}

<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** P03.03 T12, T21: account list search, sort, filter, paging and last-login tracking. */
class UserListingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        // The owner's name sorts last so it never disturbs the order being asserted.
        $this->owner = User::factory()->create(['name' => 'zz owner', 'username' => 'zz-owner', 'email' => 'zz@owner.test']);
        config([
            'role-permissions.owner_user_id' => $this->owner->id,
            'accounts.maintainer_ids' => [(string) $this->owner->id],
        ]);
    }

    /** @return array<string, array{string, string, int}> */
    public static function lists(): array
    {
        return [
            'platform' => ['platform', '/platform/security/users', 25],
            'clinic' => ['clinic', '/platform/tenants/clinic-users', 20],
        ];
    }

    public static function listRoutes(): array
    {
        return array_map(fn (array $row) => array_slice($row, 0, 2), self::lists());
    }

    #[DataProvider('listRoutes')]
    public function test_search_matches_each_field_literally_within_the_scope(string $scope, string $url): void
    {
        $this->account($scope, 'Éva Percent%', 'first-login', 'first@one.test');
        $this->account($scope, 'Second', 'under_score', 'second@two.test');
        $this->account($scope === 'platform' ? 'clinic' : 'platform', 'Éva Elsewhere', 'first-elsewhere', 'other@one.test');

        foreach ([
            'Éva' => ['first-login'],
            'FIRST-LOG' => ['first-login'],
            'two.test' => ['under_score'],
            '%' => ['first-login'],
            '_' => ['under_score'],
            '!' => [],
        ] as $term => $expected) {
            $this->assertSame($expected, $this->usernames($url.'?q='.urlencode((string) $term), 'zz-owner'), "Search for {$term}");
        }
    }

    #[DataProvider('listRoutes')]
    public function test_status_filter_and_sorting(string $scope, string $url): void
    {
        $this->account($scope, 'Bravo', 'b', 'a@sort.test');
        $this->account($scope, 'Alpha', 'a', 'c@sort.test', false);
        $this->account($scope, 'Charlie', 'c', 'b@sort.test');

        $this->assertSame(['a', 'b', 'c'], $this->usernames($url, 'zz-owner'));
        $this->assertSame(['a', 'b', 'c'], $this->usernames($url.'?status=all', 'zz-owner'));
        $this->assertSame(['c', 'b', 'a'], $this->usernames($url.'?sort=name&direction=desc', 'zz-owner'));
        $this->assertSame(['b', 'c', 'a'], $this->usernames($url.'?sort=email', 'zz-owner'));
        $this->assertSame(['a'], $this->usernames($url.'?status=inactive', 'zz-owner'));
        $this->assertSame(['b', 'c'], $this->usernames($url.'?status=active', 'zz-owner'));
        $this->assertSame(['a', 'b', 'c'], $this->usernames($url.'?sort=is_active', 'zz-owner'));
    }

    public function test_sort_values_outside_the_allow_list_are_not_used(): void
    {
        $this->account('platform', 'Alpha', 'a', 'a@sort.test');
        $this->account('clinic', 'Beta', 'b', 'b@sort.test');
        $this->actingAs($this->owner);

        $this->get('/platform/security/users?sort=password&direction=sideways')->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'name')->where('filters.direction', 'asc'));
        $this->get('/platform/tenants/clinic-users?sort=password')->assertSessionHasErrors('sort');
        $this->get('/platform/tenants/clinic-users?direction=sideways')->assertSessionHasErrors('direction');
        $this->get('/platform/tenants/clinic-users?status=any')->assertSessionHasErrors('status');
    }

    #[DataProvider('lists')]
    public function test_paging_is_stable_for_equal_sort_values_and_keeps_the_query(string $scope, string $url, int $size): void
    {
        $ids = collect(range(1, $size + 3))
            ->map(fn (int $i) => $this->account($scope, 'Same name', "same{$i}", "same{$i}@page.test")->id)->all();

        $this->actingAs($this->owner);
        $seen = [];
        foreach ([1, 2] as $number) {
            $this->get("{$url}?q=same&sort=name&page={$number}")->assertInertia(function (Assert $page) use (&$seen, $ids) {
                $accounts = $page->toArray()['props']['accounts'];
                $seen = [...$seen, ...array_column($accounts['data'], 'id')];
                $this->assertSame(count($ids), $accounts['total']);
                $link = $accounts['next_page_url'] ?? $accounts['prev_page_url'];
                $this->assertStringContainsString('q=same', $link);
                $this->assertStringContainsString('sort=name', $link);
            });
        }
        $this->assertSame($ids, $seen);
    }

    public function test_last_login_sorts_with_never_signed_in_accounts_last(): void
    {
        $this->account('platform', 'Never', 'never', 'never@login.test');
        $old = $this->account('platform', 'Old', 'old', 'old@login.test');
        $new = $this->account('platform', 'New', 'new', 'new@login.test');
        DB::table('users')->where('id', $old->id)->update(['last_login_at' => '2026-01-01 00:00:00']);
        DB::table('users')->where('id', $new->id)->update(['last_login_at' => '2026-06-01 00:00:00']);
        DB::table('users')->where('id', $this->owner->id)->update(['last_login_at' => '2026-03-01 00:00:00']);

        $url = '/platform/security/users?sort=last_login_at';
        $this->assertSame(['old', 'new', 'never'], $this->usernames($url, 'zz-owner'));
        $this->assertSame(['new', 'old', 'never'], $this->usernames($url.'&direction=desc', 'zz-owner'));
    }

    public static function listScopes(): array
    {
        return array_map(fn (array $row) => [$row[0]], self::lists());
    }

    #[DataProvider('listScopes')]
    public function test_each_successful_sign_in_updates_last_login_and_a_failed_one_does_not(string $scope): void
    {
        $account = $this->account($scope, 'Signs in', 'signs-in', 'signs@login.test');
        $login = fn (string $password) => $this->post(route('login.store'), ['email' => 'signs-in', 'password' => $password]);

        $this->travelTo('2026-02-01 08:00:00');
        $login('password')->assertSessionHasNoErrors();
        $this->assertSame('2026-02-01 08:00:00', $account->fresh()->last_login_at?->format('Y-m-d H:i:s'));
        $this->post(route('logout'));

        $this->travelTo('2026-02-02 09:00:00');
        $login('wrong')->assertSessionHasErrors('email');
        $this->assertSame('2026-02-01 08:00:00', $account->fresh()->last_login_at?->format('Y-m-d H:i:s'));
        $login('password')->assertSessionHasNoErrors();
        $this->assertSame('2026-02-02 09:00:00', $account->fresh()->last_login_at?->format('Y-m-d H:i:s'));
    }

    private function account(string $scope, string $name, string $username, string $email, bool $active = true): User
    {
        return User::factory()->create(compact('scope', 'name', 'username', 'email') + ['is_active' => $active]);
    }

    /** @return list<string> */
    private function usernames(string $url, string $except): array
    {
        $names = [];
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$names) {
            $names = array_column($page->toArray()['props']['accounts']['data'], 'username');
        });

        return array_values(array_diff($names, [$except]));
    }
}

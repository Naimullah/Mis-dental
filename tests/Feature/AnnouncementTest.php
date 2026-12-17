<?php

namespace Tests\Feature;

use App\Models\Announcements\AnnouncementPost;
use App\Models\Audit\AuditLog;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Announcements\Announcements;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** P05.04 announcement posts and P05.05 their translations. */
class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/announcements';

    private User $owner;

    private int $branch;

    private int $otherBranch;

    private int $foreignBranch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        DB::table('locales')->insertOrIgnore([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa', 'english_name' => 'Persian', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->branch = $this->makeBranch(50, 'AA');
        $this->otherBranch = $this->makeBranch(50, 'BB');
        $this->foreignBranch = $this->makeBranch(51, 'CC');
    }

    public function test_schema_keeps_the_original_columns_and_guards_ownership(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'clinic_id', 'branch_id', 'title', 'body', 'published_at', 'expires_at', 'created_by', 'status'],
            array_column(Schema::getColumns('announcement_posts'), 'name'),
        );
        $this->assertEqualsCanonicalizing(
            ['clinic_id', 'announcement_id', 'locale_code', 'title', 'body', 'deleted_at'],
            array_column(Schema::getColumns('announcement_translations'), 'name'),
        );

        $post = ['clinic_id' => 50, 'branch_id' => null, 'title' => 'T', 'body' => 'B', 'created_by' => $this->owner->id];
        $id = DB::table('announcement_posts')->insertGetId($post);
        $translation = ['clinic_id' => 50, 'announcement_id' => $id, 'locale_code' => 'fa', 'title' => 'T', 'body' => 'B'];
        DB::table('announcement_translations')->insert($translation);

        foreach ([
            'branch of another clinic' => fn () => DB::table('announcement_posts')->insert([...$post, 'branch_id' => $this->foreignBranch]),
            'blank title' => fn () => DB::table('announcement_posts')->insert([...$post, 'title' => '  ']),
            'unknown status' => fn () => DB::table('announcement_posts')->insert([...$post, 'status' => 'live']),
            'published without a time' => fn () => DB::table('announcement_posts')->insert([...$post, 'status' => 'published']),
            'expiry before publication' => fn () => DB::table('announcement_posts')->insert([...$post, 'published_at' => '2026-12-02 10:00:00', 'expires_at' => '2026-12-02 09:00:00']),
            'moved clinic' => fn () => DB::table('announcement_posts')->where('id', $id)->update(['clinic_id' => 51]),
            'deleted post' => fn () => DB::table('announcement_posts')->where('id', $id)->delete(),
            'duplicate translation' => fn () => DB::table('announcement_translations')->insert($translation),
            'translation under another clinic' => fn () => DB::table('announcement_translations')->insert([...$translation, 'clinic_id' => 51, 'locale_code' => 'fa-AF']),
            'unknown language' => fn () => DB::table('announcement_translations')->insert([...$translation, 'locale_code' => 'xx']),
            'moved translation' => fn () => DB::table('announcement_translations')->update(['locale_code' => 'fa-AF']),
        ] as $case => $write) {
            try {
                DB::transaction($write);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_draft_publish_and_archive_lifecycle_is_validated_and_audited(): void
    {
        $this->actingAs($this->owner);

        $this->post(self::URL, ['title' => ' Holiday ', 'body' => "Line one\r\nLine two", 'branch_id' => $this->branch])->assertSessionHasNoErrors();
        $post = AnnouncementPost::query()->sole();
        $this->assertSame(['Holiday', "Line one\nLine two", 'draft', $this->owner->id, null], [$post->title, $post->body, $post->status, $post->created_by, $post->published_at]);

        $input = ['title' => 'Holiday', 'body' => 'Text', 'branch_id' => $this->branch];
        foreach ([
            'title' => ['title' => str_repeat('a', 201)],
            'body' => ['body' => "Bad\u{202E}"],
            'branch_id' => ['branch_id' => $this->foreignBranch],
            'expires_at' => ['expires_at' => 'soon'],
            'created_by' => ['created_by' => 999],
            'status' => ['status' => 'published'],
            'clinic_id' => ['clinic_id' => 51],
        ] as $field => $override) {
            $this->post(self::URL, [...$input, ...$override])->assertSessionHasErrors($field);
        }
        $this->assertSame(1, AnnouncementPost::query()->count());

        $url = self::URL.'/'.$post->id;
        $this->put($url, [...$input, 'expires_at' => Date::now()->subHour()->toIso8601String()])->assertSessionHasNoErrors();
        $this->patch("{$url}/publish")->assertSessionHasErrors('expires_at');
        $this->put($url, [...$input, 'expires_at' => null])->assertSessionHasNoErrors();
        $this->patch("{$url}/publish")->assertSessionHasNoErrors();
        $this->assertSame('published', $post->refresh()->status);
        $this->patch("{$url}/publish")->assertSessionHasErrors('status');
        $this->put($url, [...$input, 'branch_id' => null])->assertSessionHasErrors('branch_id');

        $this->patch("{$url}/archive")->assertSessionHasNoErrors();
        $this->patch("{$url}/archive")->assertSessionHasNoErrors();
        $this->put($url, $input)->assertSessionHasErrors('status');
        $this->put("{$url}/translations/fa", ['title' => 'x', 'body' => 'y'])->assertSessionHasErrors('status');
        $this->delete($url)->assertStatus(405);

        $events = AuditLog::query()->where('action', 'like', 'announcement.%')->orderBy('id')->get();
        $this->assertSame(['announcement.created', 'announcement.updated', 'announcement.updated', 'announcement.published', 'announcement.archived'], $events->pluck('action')->all());
        $this->assertSame(["{$post->id}:branch:{$this->branch}"], $events->pluck('entity_id')->unique()->values()->all());
        $this->assertSame([50], $events->pluck('clinic_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    public function test_access_needs_the_permission_and_stays_inside_the_clinic(): void
    {
        $post = $this->publish(null, 'Own');
        $plain = User::factory()->create();
        $this->actingAs($plain)->get(self::URL)->assertForbidden();
        $this->actingAs($plain)->post(self::URL, [])->assertForbidden();
        try {
            app(Announcements::class)->archive($plain, Clinic::findOrFail(50), $post);
            $this->fail('The service accepted a user without the permission.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        app(PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'notice_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_ANNOUNCEMENTS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('announcements.data', 1));
        $this->actingAs($viewer)->patch(self::URL."/{$post}/archive")->assertForbidden();

        $this->actingAs($this->owner);
        $other = '/platform/tenants/clinics/51/announcements';
        $this->patch("{$other}/{$post}/archive")->assertNotFound();
        $this->get("{$other}/{$post}/translations")->assertNotFound();
        $this->get($other)->assertInertia(fn (Assert $page) => $page->has('announcements.data', 0));

        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->patch(self::URL."/{$post}/archive")->assertSessionHasErrors('status');
        $this->assertSame('published', AnnouncementPost::query()->findOrFail($post)->status);
    }

    public function test_listing_searches_filters_sorts_and_pages(): void
    {
        $this->actingAs($this->owner);
        foreach (range(1, 22) as $number) {
            $this->publish($number % 2 === 0 ? $this->branch : null, sprintf('Notice %02d', $number));
        }
        $this->publish(null, '100% closure');
        $first = AnnouncementPost::query()->orderBy('id')->firstOrFail();
        $this->put(self::URL."/{$first->id}/translations/fa", ['title' => 'جلسه', 'body' => 'متن'])->assertSessionHasNoErrors();

        $titles = fn (string $query): array => array_column($this->get(self::URL.$query)->viewData('page')['props']['announcements']['data'], 'title');
        $this->assertSame(['100% closure'], $titles('?q=%25'));
        $this->assertSame(['Notice 01'], $titles('?q='.urlencode('جلسه')));
        $this->assertSame('100% closure', $titles('?sort=title&direction=asc')[0]);
        $this->assertSame('Notice 22', $titles('?sort=title&direction=desc')[0]);
        $this->assertCount(11, $titles('?branch_id='.$this->branch));
        $this->assertSame([], $titles('?status=draft'));
        $this->assertCount(20, $titles(''));
        $this->assertCount(3, $titles('?page=2'));
    }

    public function test_clinic_users_see_only_what_their_effective_membership_allows(): void
    {
        $this->publish(null, 'Clinic wide');
        $this->publish($this->branch, 'Branch A');
        $this->publish($this->otherBranch, 'Branch B');
        $this->publish(null, 'Draft', publish: false);
        $this->publish(null, 'Scheduled', ['published_at' => Date::now()->addDay()->toIso8601String()]);
        $expired = $this->publish(null, 'Expired', ['published_at' => Date::now()->subDays(2)->toIso8601String()]);
        DB::table('announcement_posts')->where('id', $expired)->update(['expires_at' => Date::now()->subDay()->utc()->format('Y-m-d H:i:s')]);
        $archived = $this->publish(null, 'Archived');
        app(Announcements::class)->archive($this->owner, Clinic::findOrFail(50), $archived);

        $user = User::factory()->create(['scope' => 'clinic']);
        $titles = function () use ($user): array {
            $titles = array_column($this->actingAs($user)->get('/announcements')->assertOk()->viewData('page')['props']['announcements']['data'], 'title');
            sort($titles);

            return $titles;
        };

        $this->assertSame([], $titles(), 'no membership, nothing to read');
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'user_id' => $user->id, 'clinic_id' => 50, 'branch_id' => $this->branch, 'status' => 'active', 'starts_at' => Date::now()->subDay(),
        ]);
        $this->assertSame(['Branch A', 'Clinic wide'], $titles());

        DB::table('user_branch_memberships')->where('id', $membership)->update(['status' => 'suspended']);
        $this->assertSame([], $titles());

        $this->actingAs($this->owner)->get('/announcements')->assertForbidden();
        $this->actingAs($user)->get(self::URL)->assertForbidden();
    }

    public function test_translations_validate_fall_back_and_audit(): void
    {
        $post = $this->publish(null, 'Original title');
        $url = self::URL."/{$post}/translations";
        $user = User::factory()->create(['scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert([
            'user_id' => $user->id, 'clinic_id' => 50, 'branch_id' => $this->branch, 'status' => 'active', 'starts_at' => Date::now()->subDay(),
        ]);
        $read = function (string $locale) use ($user): array {
            $row = $this->actingAs($user)->withSession(['locale' => $locale])->get('/announcements')->viewData('page')['props']['announcements']['data'][0];

            return [$row['title'], $row['locale_code']];
        };

        $this->actingAs($this->owner);
        $this->put("{$url}/ps-AF", ['title' => 'x', 'body' => 'y'])->assertSessionHasErrors('locale_code');
        $this->put("{$url}/fa", ['title' => '', 'body' => ''])->assertSessionHasErrors(['title', 'body']);
        $this->put("{$url}/fa", ['title' => 'عنوان فارسی', 'body' => 'متن'])->assertSessionHasNoErrors();
        $this->put("{$url}/fa", ['title' => 'عنوان فارسی', 'body' => 'متن'])->assertSessionHasNoErrors();
        $this->assertSame(['عنوان فارسی', 'fa'], $read('fa-AF'), 'base language');

        $this->actingAs($this->owner)->put("{$url}/fa-AF", ['title' => 'عنوان دری', 'body' => 'متن'])->assertSessionHasNoErrors();
        $this->assertSame(['عنوان دری', 'fa-AF'], $read('fa-AF'), 'exact language');
        $this->assertSame(['Original title', null], $read('en'), 'original');

        // The page must not overwrite the shared interface strings or language list.
        $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF'])->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('rows', 2)->has('languageOptions')
            ->where('translations', fn ($strings) => isset($strings['Announcement translations'])));

        $this->actingAs($this->owner)->delete("{$url}/fa-AF")->assertSessionHasNoErrors();
        $this->delete("{$url}/fa")->assertSessionHasNoErrors();
        $this->assertSame(['Original title', null], $read('fa-AF'));

        $this->assertSame(
            ['announcement_translation.created', 'announcement_translation.created', 'announcement_translation.removed', 'announcement_translation.removed'],
            AuditLog::query()->where('action', 'like', 'announcement_translation.%')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_stored_markup_is_returned_as_plain_text_and_creator_survives_account_closure(): void
    {
        $script = '<script>alert(1)</script>';
        $this->actingAs($this->owner)->post(self::URL, ['title' => $script, 'body' => $script, 'branch_id' => null])->assertSessionHasNoErrors();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('announcements.data.0.body', $script));
        $this->assertStringNotContainsString($script, $this->get(self::URL)->getContent());

        $author = User::factory()->create();
        DB::table('announcement_posts')->insert(['clinic_id' => 50, 'title' => 'T', 'body' => 'B', 'created_by' => $author->id]);
        $this->actingAs($author)->delete('/settings/profile', ['password' => 'password'])->assertRedirect(route('home'));
        $this->assertFalse($author->fresh()->is_active);
        $this->assertDatabaseHas('announcement_posts', ['created_by' => $author->id, 'title' => 'T']);
    }

    /** @param array<string, mixed> $input */
    private function publish(?int $branch, string $title, array $input = [], bool $publish = true): int
    {
        $clinic = Clinic::findOrFail(50);
        $service = app(Announcements::class);
        $post = $service->save($this->owner, $clinic, null, ['title' => $title, 'body' => 'Body', 'branch_id' => $branch]);
        if ($publish) {
            $service->publish($this->owner, $clinic, $post->id, $input);
        }

        return $post->id;
    }

    private function makeBranch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => "Branch {$code[0]}"]);
    }
}

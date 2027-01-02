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
        config(['announcements.administrators' => [$this->owner->id => [
            'clinic' => 50, 'branches' => [$this->branch, $this->otherBranch], 'wide' => true,
        ]]]);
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
        $this->assertSame(['Holiday', "Line one\nLine two", 'draft', $this->owner->id, null], [$post->title, $post->body, $post->status->value, $post->created_by, $post->published_at]);

        $input = ['title' => 'Holiday', 'body' => 'Text', 'branch_id' => $this->branch];
        foreach ([
            'title' => ['title' => str_repeat('a', 181)],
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
        $this->assertSame('published', $post->refresh()->status->value);
        $this->patch("{$url}/publish")->assertSessionHasErrors('status');
        $this->put($url, [...$input, 'branch_id' => null])->assertSessionHasErrors('branch_id');

        $this->patch("{$url}/archive")->assertSessionHasNoErrors();
        $this->patch("{$url}/archive")->assertSessionHasErrors('status');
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
        config(['announcements.administrators.'.$viewer->id => ['clinic' => 50, 'branches' => [], 'wide' => true]]);
        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('announcements.data', 1));
        $this->actingAs($viewer)->patch(self::URL."/{$post}/archive")->assertForbidden();

        $this->actingAs($this->owner);
        $other = '/platform/tenants/clinics/51/announcements';
        $this->patch("{$other}/{$post}/archive")->assertForbidden();
        $this->get("{$other}/{$post}/translations")->assertForbidden();
        $this->get($other)->assertForbidden();

        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->patch(self::URL."/{$post}/archive")->assertSessionHasErrors('status');
        $this->assertSame('published', AnnouncementPost::query()->findOrFail($post)->status->value);
    }

    public function test_listing_searches_filters_sorts_and_pages(): void
    {
        $this->actingAs($this->owner);
        foreach (range(1, 22) as $number) {
            $this->publish($number % 2 === 0 ? $this->branch : null, sprintf('Notice %02d', $number));
        }
        $this->publish(null, '100% closure');
        $first = AnnouncementPost::query()->orderBy('id')->firstOrFail();
        $this->post(self::URL."/{$first->id}/translations/fa", ['title' => 'جلسه', 'body' => 'متن'])->assertSessionHasNoErrors();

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
        $this->travel(-2)->days();
        $expired = $this->publish(null, 'Expired');
        $this->travelBack();
        DB::table('announcement_posts')->where('id', $expired)->update(['expires_at' => Date::now()->subDay()->utc()->format('Y-m-d H:i:s')]);
        $archived = $this->publish(null, 'Archived');
        app(Announcements::class)->archive($this->owner, Clinic::findOrFail(50), $archived);

        $user = User::factory()->create(['scope' => 'clinic']);
        $titles = function () use ($user): array {
            $titles = array_column($this->actingAs($user)->get('/announcements')->assertOk()->viewData('page')['props']['announcements']['data'], 'title');
            sort($titles);

            return $titles;
        };

        $this->actingAs($user)->get('/announcements')->assertForbidden();
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'user_id' => $user->id, 'clinic_id' => 50, 'branch_id' => $this->branch, 'status' => 'active', 'starts_at' => Date::now()->subDay(),
        ]);
        $this->assertSame(['Branch A', 'Clinic wide'], $titles());

        DB::table('user_branch_memberships')->where('id', $membership)->update(['status' => 'suspended']);
        $this->actingAs($user)->get('/announcements')->assertForbidden();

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
        $this->post("{$url}/fa", ['title' => 'عنوان فارسی', 'body' => 'متن'])->assertSessionHasNoErrors();
        $this->put("{$url}/fa", ['title' => 'عنوان فارسی', 'body' => 'متن'])->assertSessionHasNoErrors();
        $this->assertSame(['عنوان فارسی', 'fa'], $read('fa-AF'), 'base language');

        $this->actingAs($this->owner)->post("{$url}/fa-AF", ['title' => 'عنوان دری', 'body' => 'متن'])->assertSessionHasNoErrors();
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

    public function test_translation_identity_audit_and_explicit_restore(): void
    {
        $post = $this->publish($this->branch, 'Notice');
        $url = self::URL."/{$post}/translations/en";
        $text = ['title' => str_repeat('T', 200), 'body' => 'Meeting'];
        $this->actingAs($this->owner)->from(self::URL);
        $this->putJson($url, $text)->assertUnprocessable();
        $this->postJson($url, ['clinic_id' => 51] + $text)->assertUnprocessable();
        $this->post($url, $text)->assertSessionHasNoErrors();
        $this->postJson($url, $text)->assertUnprocessable();
        $this->put($url, ['title' => 'Updated'] + $text)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('announcement_translations', ['title' => 'Updated', 'deleted_at' => null]);
        $this->delete($url)->assertSessionHasNoErrors();
        $this->postJson($url, $text)->assertUnprocessable();
        $this->putJson($url, $text)->assertUnprocessable();
        $this->patchJson($url.'/restore', $text)->assertUnprocessable();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where("translationEditor.byPost.{$post}.0.title", null)
            ->where("translationEditor.byPost.{$post}.0.body", null));
        DB::table('locales')->where('code', 'en')->update(['is_active' => false]);
        $this->patchJson($url.'/restore')->assertUnprocessable();
        DB::table('locales')->where('code', 'en')->update(['is_active' => true]);
        $this->patch($url.'/restore')->assertSessionHasNoErrors();
        $this->patchJson($url.'/restore')->assertUnprocessable();
        $this->assertDatabaseCount('announcement_translations', 1);
        $this->assertDatabaseHas('announcement_translations', ['title' => 'Updated', 'deleted_at' => null]);
        foreach (['created', 'updated', 'removed', 'restored'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['clinic_id' => 50, 'actor_id' => $this->owner->id,
                'action' => 'announcement_translation.'.$action, 'entity_id' => "{$post}:en:branch:{$this->branch}"]);
        }
        $this->expectException(QueryException::class);
        DB::table('announcement_translations')->delete();
    }

    public function test_fallback_uses_clinic_default_and_ignores_removed_rows(): void
    {
        $id = $this->publish(null, 'Original');
        $post = AnnouncementPost::findOrFail($id);
        $row = \App\Models\Announcements\AnnouncementTranslation::factory()->forPost($post)->create(['title' => 'Default']);
        $user = User::factory()->create(['scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert(['user_id' => $user->id, 'clinic_id' => 50, 'branch_id' => $this->branch,
            'status' => 'active', 'starts_at' => now()->subDay()]);
        $feed = app(\App\Services\Announcements\AnnouncementFeed::class);
        $this->assertSame('Default', $feed->paginate($user, 'fa-AF', null)->items()[0]['title']);
        $this->actingAs($this->owner)->delete(self::URL."/{$id}/translations/en")->assertSessionHasNoErrors();
        $this->assertNotNull($row->refresh()->deleted_at);
        $this->assertSame('Original', $feed->paginate($user, 'fa-AF', null)->items()[0]['title']);
    }

    public function test_translation_audit_failure_rolls_back_and_archived_post_blocks_restore(): void
    {
        $id = $this->publish(null, 'Original');
        $url = self::URL."/{$id}/translations/fa";
        $this->actingAs($this->owner)->post($url, ['title' => 'Title', 'body' => 'Text'])->assertSessionHasNoErrors();
        DB::statement("CREATE TRIGGER reject_translation_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'no audit'); END");
        try {
            app(Announcements::class)->changeTranslation($this->owner, Clinic::findOrFail(50), $id, 'fa', 'remove', []);
            $this->fail('Unaudited removal succeeded.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('no audit', $error->getMessage());
        }
        DB::statement('DROP TRIGGER reject_translation_audit');
        $this->assertDatabaseHas('announcement_translations', ['locale_code' => 'fa', 'deleted_at' => null]);
        $this->delete($url)->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$id}/archive")->assertSessionHasNoErrors();
        $this->patchJson($url.'/restore')->assertUnprocessable();
    }

    public function test_manager_needs_a_separate_restore_grant_and_current_parent_access(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $actor = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'translation_manager', 'name' => 'Translation manager',
            'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $actor->id, 'role_id' => $role, 'assigned_at' => now()]);
        $grant = function (string $code) use ($role): void {
            DB::table('role_permissions')->insert(['role_id' => $role,
                'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        };
        $grant(Permission::MANAGE_ANNOUNCEMENTS);
        $post = $this->publish($this->branch, 'Restricted');
        $url = self::URL."/{$post}/translations/fa";
        $scope = ['clinic' => 50, 'branches' => [$this->branch]];
        config(['announcements.administrators.'.$actor->id => $scope]);
        $this->actingAs($actor)->from(self::URL);
        $this->post($url, ['title' => 'Title', 'body' => 'Text'])->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->patchJson($url.'/restore')->assertForbidden();
        $grant(Permission::RESTORE_ANNOUNCEMENT_TRANSLATIONS);
        config(['announcements.administrators.'.$actor->id => ['clinic' => 50, 'branches' => [$this->otherBranch]]]);
        $this->patchJson($url.'/restore')->assertNotFound();
        config(['announcements.administrators.'.$actor->id => $scope]);
        $this->patch($url.'/restore')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('announcement_translations', ['announcement_id' => $post, 'deleted_at' => null]);
    }

    public function test_translation_operations_reject_another_clinic(): void
    {
        $other = AnnouncementPost::factory()->for(Clinic::findOrFail(51))->create();
        $translation = \App\Models\Announcements\AnnouncementTranslation::factory()->forPost($other)->create();
        $this->actingAs($this->owner);
        foreach ([50 => 404, 51 => 403] as $clinic => $status) {
            $url = "/platform/tenants/clinics/{$clinic}/announcements/{$other->id}/translations";
            $this->get($url)->assertStatus($status);
            $this->postJson($url.'/fa', ['title' => 'Title', 'body' => 'Text'])->assertStatus($status);
            $this->putJson($url.'/en', ['title' => 'Changed', 'body' => 'Text'])->assertStatus($status);
            $this->deleteJson($url.'/en')->assertStatus($status);
            $this->patchJson($url.'/en/restore')->assertStatus($status);
        }
        $this->assertDatabaseCount('announcement_translations', 1);
        $this->assertSame('Staff meeting', $translation->refresh()->title);
        $this->assertNull($translation->deleted_at);
    }

    public function test_admin_scope_limits_every_audience_and_translation_route(): void
    {
        $own = $this->publish($this->branch, 'Own', publish: false);
        $hidden = $this->publish($this->otherBranch, 'Hidden', publish: false);
        $wide = $this->publish(null, 'Wide');
        $this->actingAs($this->owner);
        config(['announcements.administrators' => []]);
        $this->get(self::URL)->assertForbidden();
        config(['announcements.administrators' => [$this->owner->id => ['clinic' => 50, 'branches' => [$this->branch]]]]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('announcements.data', 1)
            ->where('announcements.data.0.id', $own)->has('branches', 1)->where('canPostClinicWide', false));
        $this->get(self::URL.'?branch_id='.$this->otherBranch)->assertForbidden();
        $data = ['title' => 'Title', 'body' => 'Body', 'branch_id' => $this->branch];
        foreach ([$this->otherBranch, null] as $branch) {
            $input = ['branch_id' => $branch] + $data;
            $this->postJson(self::URL, $input)->assertForbidden();
            $this->putJson(self::URL.'/'.$own, $input)->assertForbidden();
        }
        foreach ([$hidden, $wide] as $id) {
            $url = self::URL.'/'.$id;
            $this->putJson($url, $data)->assertNotFound();
            $this->patchJson($url.'/publish')->assertNotFound();
            $this->patchJson($url.'/archive')->assertNotFound();
            $this->get($url.'/translations')->assertNotFound();
            $this->putJson($url.'/translations/fa', $data)->assertNotFound();
            $this->postJson($url.'/translations/fa', $data)->assertNotFound();
            $this->patchJson($url.'/translations/fa/restore')->assertNotFound();
            $this->deleteJson($url.'/translations/fa')->assertNotFound();
        }
        $this->assertDatabaseHas('announcement_posts', ['id' => $hidden, 'status' => 'draft', 'title' => 'Hidden']);
    }

    public function test_draft_archive_rejects_republication_and_retains_content(): void
    {
        $post = AnnouncementPost::factory()->for(Clinic::findOrFail(50))->create(['title' => str_repeat('a', 180)]);
        $url = self::URL.'/'.$post->id;
        $this->actingAs($this->owner)->patchJson($url.'/publish', ['published_at' => now()->subHour()->toIso8601String()])
            ->assertUnprocessable();
        $this->patch($url.'/archive')->assertSessionHasNoErrors();
        $this->patchJson($url.'/publish')->assertUnprocessable();
        $this->patchJson($url.'/archive')->assertUnprocessable();
        $this->expectException(QueryException::class);
        DB::table('announcement_posts')->where('id', $post->id)->update(['status' => 'draft']);
    }

    public function test_ambiguous_clinic_feed_is_denied(): void
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $this->publish($this->branch, 'Own');
        DB::table('user_branch_memberships')->insert(['user_id' => $user->id, 'clinic_id' => 50,
            'branch_id' => $this->branch, 'status' => 'active', 'starts_at' => now()->subDay()]);
        $this->actingAs($user)->get('/announcements')->assertOk();
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('A user belongs to one clinic');
        DB::table('user_branch_memberships')->insert(['user_id' => $user->id, 'clinic_id' => 51,
            'branch_id' => $this->foreignBranch, 'status' => 'active', 'starts_at' => now()->subDay()]);
    }

    public function test_demo_announcement_replay_preserves_ids_and_translations(): void
    {
        app(\App\Services\Roles\RoleCatalog::class)->sync(true);
        User::factory()->create()->roles()->attach(\App\Models\Roles\Role::where('code', 'platform_admin')->sole(), [
            'assigned_by' => $this->owner->id, 'assigned_at' => now(),
        ]);
        $this->seed(\Database\Seeders\Content\DemoClinicContentSeeder::class);
        $posts = DB::table('announcement_posts')->orderBy('id')->get()->all();
        $this->assertNotEmpty($posts);
        $this->assertSame('published', $posts[0]->status);
        $translations = DB::table('announcement_translations')->count();
        $this->assertGreaterThan(0, $translations);
        $this->seed(\Database\Seeders\Content\DemoClinicContentSeeder::class);
        $this->assertEquals($posts, DB::table('announcement_posts')->orderBy('id')->get()->all());
        $this->assertDatabaseCount('announcement_translations', $translations);
    }

    public function test_create_and_update_grants_are_distinct_within_one_clinic(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $grant = function (string $ability): User {
            $actor = User::factory()->create();
            config(['announcements.administrators.'.$actor->id => ['clinic' => 50, 'branches' => [$this->branch]]]);
            $role = DB::table('roles')->insertGetId(['code' => 'notice_'.$actor->id, 'name' => 'Notices '.$actor->id,
                'scope' => 'platform', 'is_system' => false]);
            foreach ([Permission::VIEW_ANNOUNCEMENTS, $ability] as $permission) {
                DB::table('role_permissions')->insert(['role_id' => $role,
                    'permission_id' => DB::table('permissions')->where('code', $permission)->value('id')]);
            }
            DB::table('user_roles')->insert(['user_id' => $actor->id, 'role_id' => $role, 'assigned_at' => now()]);

            return $actor;
        };
        $creator = $grant(Permission::CREATE_ANNOUNCEMENT_POSTS);
        $editor = $grant(Permission::UPDATE_ANNOUNCEMENT_POSTS);
        $input = ['title' => 'Notice', 'body' => 'Meeting', 'branch_id' => $this->branch];
        $this->actingAs($creator)->post(self::URL, $input)->assertSessionHasNoErrors();
        $url = self::URL.'/'.AnnouncementPost::sole()->id;
        $this->patchJson($url.'/publish')->assertForbidden();
        $this->actingAs($editor)->postJson(self::URL, $input)->assertForbidden();
        $this->put($url, ['title' => 'Edited'] + $input)->assertSessionHasNoErrors();
        $this->patch($url.'/publish')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('announcement_posts', ['title' => 'Edited', 'created_by' => $creator->id, 'status' => 'published']);
        $this->assertDatabaseHas('audit_logs', ['clinic_id' => 50, 'actor_id' => $editor->id, 'action' => 'announcement.updated']);
    }

    public function test_failed_audit_rolls_back_publish(): void
    {
        $id = $this->publish(null, 'Draft', publish: false);
        DB::statement("CREATE TRIGGER reject_notice_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'no audit'); END");
        try {
            app(Announcements::class)->publish($this->owner, Clinic::findOrFail(50), $id, []);
            $this->fail('Unaudited publication succeeded.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('no audit', $error->getMessage());
        }
        $this->assertDatabaseHas('announcement_posts', ['id' => $id, 'status' => 'draft', 'published_at' => null]);
    }

    public function test_populated_upgrade_refuses_long_titles_and_preserves_translations(): void
    {
        $connection = DB::getDefaultConnection();
        config(['database.connections.notice_upgrade' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('notice_upgrade');
        try {
            DB::unprepared("CREATE TABLE clinics(id INTEGER PRIMARY KEY);
                CREATE TABLE users(id INTEGER PRIMARY KEY);
                CREATE TABLE locales(code TEXT PRIMARY KEY);
                CREATE TABLE clinic_branches(clinic_id INTEGER, id INTEGER, UNIQUE(clinic_id,id));
                INSERT INTO clinics VALUES(50);
                INSERT INTO users VALUES(7);
                INSERT INTO locales VALUES('fa');");
            (require database_path('migrations/content/2026_12_02_000000_create_announcement_tables.php'))->up();
            $upgrade = require database_path('migrations/content/2027_01_01_000500_harden_announcement_posts.php');
            DB::table('announcement_posts')->insert(['id' => 81, 'clinic_id' => 50, 'created_by' => 7,
                'title' => str_repeat('a', 181), 'body' => 'Body', 'status' => 'published', 'published_at' => '2026-01-01 10:00:00']);
            DB::table('announcement_translations')->insert(['clinic_id' => 50, 'announcement_id' => 81,
                'locale_code' => 'fa', 'title' => 'عنوان', 'body' => 'متن']);
            try {
                $upgrade->up();
                $this->fail('Overlong title silently accepted');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('180', $error->getMessage());
            }
            $this->assertSame(181, strlen(DB::table('announcement_posts')->value('title')));
            DB::table('announcement_posts')->update(['title' => 'Welcome']);
            $before = DB::table('announcement_posts')->first();
            $upgrade->up();
            $this->assertEquals($before, DB::table('announcement_posts')->first());
            $this->assertSame('عنوان', DB::table('announcement_translations')->where('announcement_id', 81)->value('title'));
            DB::statement('ALTER TABLE announcement_translations ADD COLUMN deleted_at DATETIME NULL');
            DB::table('locales')->insert(['code' => 'en']);
            DB::table('announcement_translations')->insert(['clinic_id' => 50, 'announcement_id' => 81,
                'locale_code' => 'en', 'title' => 'Removed', 'body' => 'Text', 'deleted_at' => '2026-01-03 10:00:00']);
            $rows = DB::table('announcement_translations')->orderBy('locale_code')->get()->all();
            (require database_path('migrations/content/2027_01_01_000600_harden_announcement_translations.php'))->up();
            $this->assertEquals($rows, DB::table('announcement_translations')->orderBy('locale_code')->get()->all());
            $this->assertContains('clinics', array_column(DB::select('PRAGMA foreign_key_list(announcement_translations)'), 'table'));
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
            $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        } finally {
            DB::setDefaultConnection($connection);
            DB::purge('notice_upgrade');
        }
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

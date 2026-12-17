<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConsentTemplateVersionAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_CONSENT_TEMPLATES, Permission::VIEW_CONSENT_TEMPLATE_VERSIONS,
        Permission::CREATE_CONSENT_TEMPLATE_VERSIONS, Permission::UPDATE_CONSENT_TEMPLATE_VERSIONS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        foreach ([41, 42] as $id) {
            $this->ensureClinic($id);
            DB::table('clinics')->where('id', $id)->update(['status' => 'active']);
            DB::table('clinic_branches')->insert(['id' => $id, 'clinic_id' => $id, 'code' => 'MAIN', 'name' => 'Test']);
        }
        DB::table('locales')->insert(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
        DB::table('locales')->insert(['code' => 'xx', 'english_name' => 'Inactive', 'text_direction' => 'LTR', 'is_active' => false]);
    }

    /** @param list<string> $grants */
    private function member(array $grants = self::ALL, string $role = 'clinic_admin', int $clinicId = 41): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinicId, 'branch_id' => $clinicId, 'user_id' => $user->id, 'status' => 'active',
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'),
        ]);
        $roleId = DB::table('roles')->where('code', $role)->where('scope', 'clinic')->sole()->id;
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membership, 'role_id' => $roleId, 'assigned_by' => User::factory()->create()->id,
        ]);
        foreach (Permission::whereIn('code', $grants)->pluck('id') as $id) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $id]);
        }

        return $user;
    }

    private function url(ConsentTemplate $template, string $suffix = ''): string
    {
        return "/clinic/{$template->clinic_id}/consent-templates/{$template->id}/versions{$suffix}";
    }

    /** @return array<string, string> */
    private function input(array $override = []): array
    {
        return $override + [
            'locale_code' => 'en', 'version_code' => 'v1', 'effective_from' => '2026-01-01', 'content' => "Synthetic wording one\nline two",
        ];
    }

    private function template(int $clinic = 41): ConsentTemplate
    {
        return ConsentTemplate::factory()->create(['clinic_id' => $clinic]);
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', Permission::where('code', $code)->value('id'))->delete();
    }

    private function days(int $n): string
    {
        return now()->utc()->addDays($n)->format('Y-m-d');
    }

    public function test_publish_and_end_are_audited_without_wording_hash_or_key_and_the_list_hides_them(): void
    {
        $template = $this->template();
        $this->actingAs($this->member());
        $this->post($this->url($template), $this->input())->assertRedirect()->assertSessionHasNoErrors();

        $version = ConsentTemplateVersion::sole()->makeVisible('content_storage_key');
        $this->assertSame('V1', $version->version_code);
        $text = Storage::disk('local')->get($version->content_storage_key);
        $this->assertSame("Synthetic wording one\nline two", $text);
        $this->assertSame(hash('sha256', $text), $version->text_hash);
        $this->assertSame("consent-templates/41/{$template->id}/en/V1.txt", $version->content_storage_key);

        $this->patch($this->url($template, "/{$version->id}/end"), ['effective_to' => $this->days(5)])->assertSessionHasNoErrors();
        $this->assertSame($this->days(5), ConsentTemplateVersion::sole()->effective_to->format('Y-m-d'));

        $this->assertSame(['consent_template_version.created', 'consent_template_version.ended'],
            AuditLog::where('entity_type', 'consent_template_version')->orderBy('id')->pluck('action')->all());
        foreach (AuditLog::where('entity_type', 'consent_template_version')->get() as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        foreach (['Synthetic wording', 'consent-templates/', $version->text_hash] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }

        $response = $this->getJson($this->url($template))->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.status', 'current')->assertJsonPath('data.0.version_code', 'V1');
        $body = $response->getContent();
        $this->assertStringNotContainsString('content_storage_key', $body);
        $this->assertStringNotContainsString('consent-templates/', $body);
        $this->assertStringNotContainsString('Synthetic wording', $body);
        $response->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_validation_rejects_bad_and_forbidden_fields(): void
    {
        $template = $this->template();
        $this->actingAs($this->member());
        $url = $this->url($template);
        foreach ([
            ['locale_code' => ''], ['locale_code' => 'zz'], ['locale_code' => 'xx'], ['version_code' => ''], ['version_code' => 'bad code'],
            ['version_code' => str_repeat('V', 41)], ['version_code' => '-V1'], ['effective_from' => ''], ['effective_from' => '05/01/2026'],
            ['effective_from' => '2026-02-30'], ['content' => ''], ['content' => str_repeat('a', 50001)], ['content' => "a\0b"],
        ] as $bad) {
            $this->from($url)->post($url, $this->input($bad))->assertSessionHasErrors();
        }
        foreach (['text_hash' => str_repeat('a', 64), 'content_storage_key' => 'x', 'clinic_id' => 9, 'template_id' => 9, 'created_by' => 9, 'effective_to' => '2026-02-01', 'updated_by' => 9] as $field => $value) {
            $this->from($url)->post($url, $this->input([$field => $value]))->assertSessionHasErrors('request');
        }
        $this->assertDatabaseCount('consent_template_versions', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->post($url, $this->input())->assertSessionHasNoErrors();
        $id = ConsentTemplateVersion::value('id');
        $this->from($url)->patch($this->url($template, "/$id/end"), ['effective_to' => $this->days(3), 'content' => 'x'])->assertSessionHasErrors('request');
        $this->assertNull(ConsentTemplateVersion::find($id)->effective_to);
        $this->putJson($url."/$id", ['content' => 'x'])->assertNotFound();
        $this->deleteJson($url."/$id")->assertNotFound();
    }

    public function test_periods_codes_end_dates_and_archived_templates_are_enforced(): void
    {
        $template = $this->template();
        $this->actingAs($this->member());
        $url = $this->url($template);
        $this->post($url, $this->input())->assertSessionHasNoErrors();
        $v1 = ConsentTemplateVersion::value('id');

        $this->from($url)->post($url, $this->input(['version_code' => 'V2', 'effective_from' => '2026-06-01']))->assertSessionHasErrors('effective_from');
        $this->post($url, $this->input(['version_code' => 'V1', 'locale_code' => 'fa-AF', 'content' => 'متن مصنوعی']))->assertSessionHasNoErrors();

        $end = $this->days(10);
        $this->from($url)->patch($this->url($template, "/$v1/end"), ['effective_to' => '2026-01-01'])->assertSessionHasErrors('effective_to');
        $this->from($url)->patch($this->url($template, "/$v1/end"), ['effective_to' => '2025-12-31'])->assertSessionHasErrors('effective_to');
        $this->from($url)->patch($this->url($template, "/$v1/end"), ['effective_to' => '2026-02-30'])->assertSessionHasErrors('effective_to');
        $this->patch($this->url($template, "/$v1/end"), ['effective_to' => $end])->assertSessionHasNoErrors();
        $this->from($url)->patch($this->url($template, "/$v1/end"), ['effective_to' => $this->days(20)])->assertSessionHasErrors('effective_to');

        $this->from($url)->post($url, $this->input(['effective_from' => $end]))->assertSessionHasErrors('version_code');
        $this->post($url, $this->input(['version_code' => 'V2', 'effective_from' => $end]))->assertSessionHasNoErrors();
        $this->from($url)->post($url, $this->input(['version_code' => 'V3', 'effective_from' => $this->days(5)]))->assertSessionHasErrors('effective_from');

        $dari = ConsentTemplateVersion::where('locale_code', 'fa-AF')->value('id');
        $this->patch($this->url($template, "/$dari/end"), ['effective_to' => $this->days(30)])->assertSessionHasNoErrors();
        $this->post($url, $this->input(['version_code' => 'V9', 'locale_code' => 'fa-AF', 'effective_from' => '2999-01-01']))->assertSessionHasNoErrors();
        $future = ConsentTemplateVersion::where('version_code', 'V9')->value('id');
        $this->patch($this->url($template, "/$future/end"), ['effective_to' => '2999-01-01'])->assertSessionHasNoErrors();
        $this->getJson($url.'?q=V9')->assertJsonPath('data.0.status', 'withdrawn');

        $template->delete();
        $this->from($url)->post($url, $this->input(['version_code' => 'V8', 'effective_from' => '2999-06-01']))->assertSessionHasErrors('template');
        $this->assertSame(['V1', 'V1', 'V2', 'V9'], ConsentTemplateVersion::orderBy('id')->pluck('version_code')->all());
    }

    public function test_default_deny_and_each_action_needs_its_own_permission(): void
    {
        $template = $this->template();
        $owner = $this->member();
        $this->actingAs($owner)->post($this->url($template), $this->input())->assertSessionHasNoErrors();
        $id = ConsentTemplateVersion::value('id');
        $url = $this->url($template);
        $view = [Permission::VIEW_CONSENT_TEMPLATES, Permission::VIEW_CONSENT_TEMPLATE_VERSIONS];

        $matrix = [
            'no grants' => [[], 'clinic_admin', [403, 403, 403]],
            'versions view without template view' => [[Permission::VIEW_CONSENT_TEMPLATE_VERSIONS, Permission::CREATE_CONSENT_TEMPLATE_VERSIONS, Permission::UPDATE_CONSENT_TEMPLATE_VERSIONS], 'clinic_admin', [403, 403, 403]],
            'template view only' => [[Permission::VIEW_CONSENT_TEMPLATES], 'clinic_admin', [403, 403, 403]],
            'view only' => [$view, 'clinic_admin', [200, 403, 403]],
            'create only' => [[...$view, Permission::CREATE_CONSENT_TEMPLATE_VERSIONS], 'clinic_admin', [200, 303, 403]],
            'update only' => [[...$view, Permission::UPDATE_CONSENT_TEMPLATE_VERSIONS], 'clinic_admin', [200, 403, 303]],
            'granted to a non-admin role' => [self::ALL, 'dentist', [403, 403, 403]],
        ];
        $n = 0;
        foreach ($matrix as $name => [$grants, $role, [$list, $create, $end]]) {
            // Roles are shared rows, so every case starts from an empty grant set.
            DB::table('role_permissions')->whereIn('role_id', DB::table('roles')->where('scope', 'clinic')->pluck('id'))
                ->whereIn('permission_id', Permission::whereIn('code', self::ALL)->pluck('id'))->delete();
            $user = $this->member($grants, $role);
            if ($role === 'dentist') {
                foreach (Permission::whereIn('code', self::ALL)->pluck('id') as $pid) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => DB::table('roles')->where('code', 'dentist')->where('scope', 'clinic')->value('id'), 'permission_id' => $pid]);
                }
            }
            $this->actingAs($user);
            $this->getJson($url)->assertStatus($list, "list: $name");
            $this->post($url, $this->input(['locale_code' => 'fa-AF', 'version_code' => 'N'.++$n, 'effective_from' => '2999-0'.min($n, 9).'-01']))->assertStatus($create, "create: $name");
            $this->patch($this->url($template, "/$id/end"), ['effective_to' => $this->days(3)])->assertStatus($end, "end: $name");
        }
        auth()->logout();
        $this->getJson($url)->assertUnauthorized();

        $inactive = $this->member();
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($inactive)->getJson($url)->assertForbidden();
    }

    public function test_revocation_applies_to_the_next_request(): void
    {
        $template = $this->template();
        $this->actingAs($this->member());
        $this->post($this->url($template), $this->input())->assertSessionHasNoErrors();
        $this->revoke(Permission::CREATE_CONSENT_TEMPLATE_VERSIONS);
        $this->post($this->url($template), $this->input(['version_code' => 'V2', 'effective_from' => '2999-01-01']))->assertForbidden();
        $this->revoke(Permission::VIEW_CONSENT_TEMPLATES);
        $this->getJson($this->url($template))->assertForbidden();
        $this->assertDatabaseCount('consent_template_versions', 1);
    }

    public function test_another_clinic_cannot_read_publish_or_end(): void
    {
        $mine = $this->template(41);
        $theirs = $this->template(42);
        $this->actingAs($this->member())->post($this->url($mine), $this->input())->assertSessionHasNoErrors();
        $id = ConsentTemplateVersion::value('id');
        $this->actingAs($this->member(self::ALL, 'clinic_admin', 42));

        $this->getJson($this->url($mine))->assertForbidden();
        $this->post($this->url($mine), $this->input(['version_code' => 'V2']))->assertForbidden();
        $this->patch($this->url($mine, "/$id/end"), ['effective_to' => $this->days(3)])->assertForbidden();
        // Their own clinic's URL with my template or version ids.
        $this->getJson("/clinic/42/consent-templates/{$mine->id}/versions")->assertNotFound();
        $this->post("/clinic/42/consent-templates/{$mine->id}/versions", $this->input(['version_code' => 'V2']))->assertNotFound();
        $this->patch("/clinic/42/consent-templates/{$theirs->id}/versions/$id/end", ['effective_to' => $this->days(3)])->assertNotFound();
        $this->patch("/clinic/42/consent-templates/{$mine->id}/versions/$id/end", ['effective_to' => $this->days(3)])->assertNotFound();

        $this->assertNull(ConsentTemplateVersion::find($id)->effective_to);
        $this->assertDatabaseCount('consent_template_versions', 1);
    }

    public function test_listing_searches_filters_sorts_and_paginates_inside_one_template(): void
    {
        $template = $this->template();
        $other = $this->template();
        $this->actingAs($this->member());
        $url = $this->url($template);
        foreach (range(1, 12) as $n) {
            ConsentTemplateVersion::factory()->forTemplate($template)->create([
                'version_code' => sprintf('R%02d', $n), 'locale_code' => $n % 2 ? 'en' : 'fa-AF',
                'effective_from' => sprintf('2026-%02d-01', $n), 'effective_to' => sprintf('2026-%02d-01', $n),
            ]);
        }
        ConsentTemplateVersion::factory()->forTemplate($other)->create(['version_code' => 'R99']);

        $this->getJson($url.'?per_page=10')->assertJsonPath('total', 12)->assertJsonCount(10, 'data')->assertJsonPath('data.0.version_code', 'R12');
        $this->getJson($url.'?per_page=10&page=2')->assertJsonCount(2, 'data');
        $this->getJson($url.'?sort=version_code&dir=asc&per_page=10')->assertJsonPath('data.0.version_code', 'R01');
        $this->getJson($url.'?locale=fa-AF')->assertJsonPath('total', 6);
        $this->getJson($url.'?q=R0')->assertJsonPath('total', 9);
        $this->getJson($url.'?q=%25')->assertJsonPath('total', 0);
        $this->getJson($url.'?sort=text_hash')->assertUnprocessable();
        $this->getJson($url.'?per_page=7')->assertUnprocessable();
    }

    public function test_failed_audit_rolls_back_the_row_and_removes_the_file(): void
    {
        $template = $this->template();
        $this->actingAs($this->member());
        DB::unprepared("CREATE TRIGGER fail_version_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'consent_template_version.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->withoutExceptionHandling()->post($this->url($template), $this->input());
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertDatabaseCount('consent_template_versions', 0);
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
        DB::unprepared('DROP TRIGGER fail_version_audit');
        $this->withExceptionHandling()->post($this->url($template), $this->input())->assertSessionHasNoErrors();

        $id = ConsentTemplateVersion::value('id');
        DB::unprepared("CREATE TRIGGER fail_end_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'consent_template_version.ended' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->withoutExceptionHandling()->patch($this->url($template, "/$id/end"), ['effective_to' => $this->days(3)]);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertNull(ConsentTemplateVersion::find($id)->effective_to);
        }
    }

    public function test_the_versions_page_renders_filters_and_hides_controls_without_permission(): void
    {
        $this->withoutVite();
        $template = $this->template();
        $other = $this->template();
        foreach (range(1, 12) as $n) {
            ConsentTemplateVersion::factory()->forTemplate($template)->create([
                'version_code' => sprintf('R%02d', $n), 'locale_code' => $n % 2 ? 'en' : 'fa-AF',
                'effective_from' => sprintf('2026-%02d-01', $n), 'effective_to' => sprintf('2026-%02d-01', $n),
            ]);
        }
        ConsentTemplateVersion::factory()->forTemplate($other)->create(['version_code' => 'R99']);
        $url = $this->url($template);

        $this->actingAs($this->member())->get($url.'?per_page=10&q=R&locale=en&sort=version_code&dir=asc')
            ->assertInertia(fn ($page) => $page->component('clinic/consent-templates/versions')
                ->where('template.consent_code', $template->consent_code)->where('template.archived', false)
                ->where('versions.total', 6)->has('versions.data', 6)->where('versions.data.0.version_code', 'R01')
                ->where('versions.data.0.status', 'withdrawn')->where('abilities.create', true)->where('abilities.update', true)
                ->where('base', $url)->where('backUrl', '/clinic/41/consent-templates')->has('locales', 2)
                ->missing('versions.data.0.content_storage_key')->missing('versions.data.0.content'));
        $this->get($url.'?per_page=10&page=2')->assertInertia(fn ($page) => $page->has('versions.data', 2));
        $this->get($url.'?sort=text_hash')->assertSessionHasErrors('sort');

        // Roles are shared rows, so each case starts from an empty grant set.
        $reset = fn () => DB::table('role_permissions')->whereIn('permission_id', Permission::whereIn('code', [...self::ALL, Permission::CREATE_CONSENT_TEMPLATES])->pluck('id'))->delete();
        $reset();
        $this->actingAs($this->member([Permission::VIEW_CONSENT_TEMPLATES, Permission::VIEW_CONSENT_TEMPLATE_VERSIONS]))->get($url)
            ->assertInertia(fn ($page) => $page->where('abilities.create', false)->where('abilities.update', false));
        $reset();
        $this->actingAs($this->member([Permission::VIEW_CONSENT_TEMPLATES]))->get($url)->assertForbidden();
        $reset();
        $this->actingAs($this->member(self::ALL, 'clinic_admin', 42))->get($url)->assertForbidden();

        $this->actingAs($this->member([...self::ALL, Permission::CREATE_CONSENT_TEMPLATES]))->get('/clinic/41/consent-templates')
            ->assertInertia(fn ($page) => $page->where('abilities.versions', true));
        $reset();
        $this->actingAs($this->member([Permission::VIEW_CONSENT_TEMPLATES]))->get('/clinic/41/consent-templates')
            ->assertInertia(fn ($page) => $page->where('abilities.versions', false));

        $reset();
        $template->delete();
        $this->actingAs($this->member())->get($url)->assertInertia(fn ($page) => $page->where('template.archived', true)->where('abilities.create', false));
    }
}

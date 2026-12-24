<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Documents\DocumentTemplate;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 118 document_templates: clinic and branch scope, sheet cases, versions, audit and database guards. */
class DocumentTemplateTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/document-templates';

    private User $actor;

    private int $branch;

    private int $otherBranch;

    private int $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(Permission::VIEW_DOCUMENT_TEMPLATES, Permission::CREATE_DOCUMENT_TEMPLATES, Permission::UPDATE_DOCUMENT_TEMPLATES);
        $this->branch = (int) DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        // A second branch of the same clinic where the administrator has no membership.
        $this->otherBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->foreign = DocumentTemplate::factory()->create(['clinic_id' => 51, 'code' => 'other-receipt', 'title' => 'Other clinic'])->id;
        $this->actingAs($this->actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = [], bool $creating = true): array
    {
        $data = ['code' => 'patient-receipt', 'branch_id' => '', 'document_type' => 'receipt', 'locale_code' => 'en', 'title' => 'Patient receipt',
            'paper_size' => 'A5', 'numbering_system_code' => '', 'header_text' => "Secret header\r\nsecond line", 'footer_text' => '', 'show_logo' => true, ...$override];
        if (! $creating) {
            unset($data['code'], $data['branch_id']);
        }

        return $data;
    }

    private function made(): DocumentTemplate
    {
        return DocumentTemplate::query()->where('clinic_id', 50)->sole();
    }

    public function test_a_valid_create_and_update_succeed_are_versioned_and_audited_without_the_text(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $template = $this->made();
        $this->assertSame(['Patient receipt', 'Patient receipt', 1, null, null, true], [$template->title, $template->name, $template->version_no, $template->branch_id, $template->footer_text, $template->show_logo]);
        $this->assertSame("Secret header\nsecond line", $template->header_text);
        $url = self::URL.'/'.$template->id;
        $this->put($url, $this->input(creating: false))->assertSessionHasNoErrors();
        $this->assertSame(1, $template->fresh()->version_no);
        $this->put($url, $this->input(['title' => 'Receipt v2', 'numbering_system_code' => 'arabext'], creating: false))->assertSessionHasNoErrors();
        $this->assertSame([2, 'Receipt v2', 'Receipt v2', 'arabext'], [$template->fresh()->version_no, $template->fresh()->title, $template->fresh()->name, $template->fresh()->numbering_system_code]);
        $this->patch($url.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['is_active' => true])->assertSessionHasNoErrors();

        $logs = AuditLog::where('entity_type', 'document_template')->where('clinic_id', 50)->get();
        $this->assertEqualsCanonicalizing(['clinic.document_template_created', 'clinic.document_template_updated',
            'clinic.document_template_deactivated', 'clinic.document_template_activated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->actor->id, (int) $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $stored = DB::table('audit_logs')->get()->toJson().DB::table('audit_log_changes')->get()->toJson();
        $this->assertStringNotContainsString('Secret header', $stored);
    }

    public function test_bad_input_is_refused(): void
    {
        foreach (['code' => 'Bad Code', 'document_type' => 'letter', 'paper_size' => 'A0', 'numbering_system_code' => 'roman',
            'title' => "bad\u{202E}", 'header_text' => "bad\x07", 'locale_code' => 'zz', 'branch_id' => 999999] as $field => $value) {
            $this->post(self::URL, array_replace($this->input(), [$field => $value]))->assertSessionHasErrors($field);
        }
        $this->post(self::URL, $this->input(['clinic_id' => 51, 'version_no' => 9, 'is_active' => false, 'name' => 'x']))
            ->assertSessionHasErrors(['clinic_id', 'version_no', 'is_active', 'name']);
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('code');
        $this->put(self::URL.'/'.$this->made()->id, $this->input())->assertSessionHasErrors(['code', 'branch_id']);
    }

    public function test_another_clinics_records_cannot_be_linked_read_or_changed(): void
    {
        $foreignBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'FOREIGN', 'name' => 'Foreign']);
        $this->post(self::URL, $this->input(['branch_id' => $foreignBranch]))->assertSessionHasErrors('branch_id');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/document-templates/index')->has('templates.data', 0));
        $this->put(self::URL.'/'.$this->foreign, $this->input(creating: false))->assertNotFound();
        $this->patch(self::URL.'/'.$this->foreign.'/status', ['is_active' => false])->assertNotFound();
        $this->get('/clinic/51/document-templates')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('templates'));
        $this->post('/clinic/51/document-templates', $this->input())->assertForbidden();
        $this->assertDatabaseHas('document_templates', ['id' => $this->foreign, 'title' => 'Other clinic', 'is_active' => true]);
        $this->assertDatabaseCount('document_templates', 1);
    }

    public function test_a_user_without_that_branch_is_denied(): void
    {
        $theirs = DocumentTemplate::factory()->create(['clinic_id' => 50, 'branch_id' => $this->otherBranch, 'title' => 'Second branch only']);
        $this->post(self::URL, $this->input(['branch_id' => $this->otherBranch]))->assertForbidden();
        $this->put(self::URL.'/'.$theirs->id, $this->input(creating: false))->assertForbidden();
        $this->patch(self::URL.'/'.$theirs->id.'/status', ['is_active' => false])->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('templates.data', 0)->has('branches', 1));
        $this->get(self::URL.'?branch='.$this->otherBranch)->assertInertia(fn (Assert $page) => $page->has('templates.data', 0));

        $this->post(self::URL, $this->input(['branch_id' => $this->branch]))->assertSessionHasNoErrors();
        $this->assertSame($this->branch, DocumentTemplate::query()->where('code', 'patient-receipt')->sole()->branch_id);
        DB::table('clinic_branches')->where('id', $this->branch)->update(['status' => 'closed']);
        // A closed branch grants nothing, so the administrator's only membership no longer opens the page.
        $this->post(self::URL, $this->input(['code' => 'closed-one', 'branch_id' => $this->branch]))->assertForbidden();
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        $template = DocumentTemplate::factory()->create(['clinic_id' => 50]);
        $this->revoke(Permission::CREATE_DOCUMENT_TEMPLATES);
        $this->revoke(Permission::UPDATE_DOCUMENT_TEMPLATES);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])
            ->where('templates.data.0.can_update', false)->where('clinicContext.documentTemplates', true));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL.'/'.$template->id, $this->input(creating: false))->assertForbidden();
        $this->revoke(Permission::VIEW_DOCUMENT_TEMPLATES);
        $this->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
        auth()->logout();
        $this->get(self::URL)->assertRedirect(route('login'));
    }

    public function test_listing_searches_filters_sorts_and_paginates(): void
    {
        foreach (range(1, 26) as $number) {
            DocumentTemplate::factory()->create(['clinic_id' => 50, 'code' => sprintf('t-%02d', $number), 'title' => sprintf('Title %02d', $number)]);
        }
        DB::table('document_templates')->where('code', 't-26')->update(['title' => '100% done', 'document_type' => 'invoice', 'is_active' => false]);

        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->where('templates.total', 26)->has('templates.data', 1));
        $this->get(self::URL.'?q=t-07')->assertInertia(fn (Assert $page) => $page->where('templates.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('templates.total', 1));
        $this->get(self::URL.'?type=invoice&status=inactive&locale=en&branch=clinic')->assertInertia(fn (Assert $page) => $page->where('templates.total', 1));
        $this->get(self::URL.'?sort=title&dir=desc')->assertInertia(fn (Assert $page) => $page->where('templates.data.0.title', 'Title 25'));
        $this->get(self::URL.'?sort=id;drop')->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'title'));
    }

    public function test_an_audit_failure_rolls_the_write_back(): void
    {
        DB::unprepared("CREATE TRIGGER stop_template_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'document_template' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, $this->input())->assertServerError();
        $this->assertDatabaseCount('document_templates', 1);
    }

    public function test_the_database_completes_old_style_rows_and_guards_the_record(): void
    {
        $id = DB::table('document_templates')->insertGetId(['clinic_id' => 50, 'code' => 'PRESCRIPTION', 'name' => 'Prescription']);
        $row = (array) DB::table('document_templates')->find($id);
        $this->assertSame(['prescription', 'en', 'Prescription', 'A4', 1], [$row['document_type'], $row['locale_code'], $row['title'], $row['paper_size'], (int) $row['version_no']]);

        $query = fn () => DB::table('document_templates')->where('id', $id);
        $foreignBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'FOREIGN', 'name' => 'Foreign']);
        foreach ([
            fn () => $query()->update(['clinic_id' => 51]),
            fn () => $query()->update(['branch_id' => $this->branch]),
            fn () => $query()->update(['title' => '  ']),
            fn () => $query()->update(['document_type' => 'letter']),
            fn () => $query()->update(['locale_code' => 'zz']),
            fn () => $query()->update(['paper_size' => 'A0']),
            fn () => $query()->update(['version_no' => 0]),
            fn () => DB::table('document_templates')->insert(['clinic_id' => 50, 'code' => 'x', 'name' => 'x', 'branch_id' => $foreignBranch]),
            fn () => $query()->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('document_templates', 2);
            }
        }
    }

    public function test_the_migration_completes_existing_rows(): void
    {
        $migration = require database_path('migrations/clinics/2026_12_23_190000_extend_document_templates.php');
        $later = require database_path('migrations/clinics/2026_12_23_200000_restrict_branch_print_templates.php');
        $later->down();
        $migration->down();
        $id = DB::table('document_templates')->insertGetId(['clinic_id' => 50, 'code' => 'PATIENT_RECEIPT', 'name' => 'Patient receipt']);
        $migration->up();
        $later->up();

        $row = (array) DB::table('document_templates')->find($id);
        $this->assertSame(['receipt', 'en', 'Patient receipt', 'A4', 1], [$row['document_type'], $row['locale_code'], $row['title'], $row['paper_size'], (int) $row['version_no']]);
    }
}

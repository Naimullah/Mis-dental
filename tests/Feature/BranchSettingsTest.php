<?php

namespace Tests\Feature;

use App\Models\Branches\BranchSetting;
use App\Models\Documents\DocumentTemplate;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BranchSettingsTest extends TestCase
{
    use RefreshDatabase;

    private int $branch;

    private string $url;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main']);
        $this->url = "/platform/tenants/clinics/50/branches/{$this->branch}/settings";
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_overrides_show_inherited_values_and_reset_with_audit(): void
    {
        DB::table('clinic_settings')->insert(['clinic_id' => 50, 'appointment_buffer_minutes' => 20, 'online_booking_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('locales')->where('code', 'en')->update(['default_calendar_code' => 'persian']);
        $template = DB::table('document_templates')->insertGetId(['clinic_id' => 50, 'name' => 'Clinic invoice', 'code' => 'invoice']);
        $this->actingAs($this->owner)->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/branches/settings/show')
            ->where('inherited.booking_buffer_minutes', 20)
            ->where('inherited.online_booking_enabled', true)
            ->where('inherited.local_calendar_code', 'persian')
            ->where('overrides.booking_buffer_minutes', null)
            ->where('templates.0.id', $template));

        $changes = $this->overrides(['booking_buffer_minutes' => 0, 'online_booking_enabled' => false, 'print_template_id' => $template]);
        $this->put($this->url, $changes)->assertRedirect();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->where('overrides.booking_buffer_minutes', 0)
            ->where('overrides.online_booking_enabled', false));
        $this->put($this->url, $changes)->assertRedirect();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'branch.settings_updated')->count());
        $this->put($this->url, $this->overrides())->assertRedirect();
        $this->assertDatabaseHas('branch_settings', ['clinic_id' => 50, 'branch_id' => $this->branch, 'online_booking_enabled' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.settings_reset', 'clinic_id' => 50]);
    }

    public function test_permissions_scope_and_input_rules(): void
    {
        $this->actingAs(User::factory()->create())->get($this->url)->assertForbidden();
        $this->put($this->url, $this->overrides())->assertForbidden();
        $this->actingAs($this->owner)->get(str_replace('clinics/50', 'clinics/51', $this->url))->assertNotFound();
        $foreign = DB::table('document_templates')->insertGetId(['clinic_id' => 51, 'name' => 'Other invoice', 'code' => 'invoice']);
        $this->put($this->url, $this->overrides(['print_template_id' => $foreign]))->assertSessionHasErrors('print_template_id');
        $this->put($this->url, $this->overrides([
            'booking_buffer_minutes' => 121,
            'local_calendar_code' => 'unknown',
            'invoice_due_days' => -1,
            'clinic_id' => 51,
        ]))->assertSessionHasErrors(['booking_buffer_minutes', 'local_calendar_code', 'invoice_due_days', 'clinic_id']);
        $this->assertDatabaseEmpty('branch_settings');
    }

    public function test_database_enforces_ownership_uniqueness_bounds_and_immutable_identity(): void
    {
        $row = ['clinic_id' => 50, 'branch_id' => $this->branch];
        $foreign = DB::table('document_templates')->insertGetId(['clinic_id' => 51, 'name' => 'Other invoice', 'code' => 'invoice']);
        $this->rejects(fn () => DB::table('branch_settings')->insert([...$row, 'clinic_id' => 51]));
        $this->rejects(fn () => DB::table('branch_settings')->insert([...$row, 'print_template_id' => $foreign]));
        $this->rejects(fn () => DB::table('branch_settings')->insert([...$row, 'booking_buffer_minutes' => -1]));
        $this->rejects(fn () => DB::table('branch_settings')->insert([...$row, 'invoice_due_days' => 366]));
        $this->rejects(fn () => DB::table('branch_settings')->insert([...$row, 'local_calendar_code' => 'unknown']));
        $id = DB::table('branch_settings')->insertGetId([...$row, 'invoice_due_days' => 365, 'local_calendar_code' => 'persian']);
        $this->rejects(fn () => DB::table('branch_settings')->where('id', $id)->update(['local_calendar_code' => 'unknown']));
        $this->rejects(fn () => DB::table('branch_settings')->where('id', $id)->update(['invoice_due_days' => 366]));
        $this->rejects(fn () => DB::table('branch_settings')->insert($row));
        $this->rejects(fn () => DB::table('branch_settings')->where('id', $id)->update(['id' => $id + 1]));
    }

    public function test_reader_cannot_edit_and_manager_can_create_and_select_a_template(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $reader = User::factory()->create();
        $role = DB::table('roles')->insertGetId([
            'code' => 'branch_settings_reader', 'name' => 'Branch settings reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        $grant = fn (string $code) => DB::table('role_permissions')->insert([
            'role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
        ]);
        $grant(Permission::VIEW_BRANCH_SETTINGS);
        DB::table('user_roles')->insert(['user_id' => $reader->id, 'role_id' => $role, 'assigned_at' => now()]);
        $data = ['code' => 'standard-invoice', 'name' => 'Standard invoice'];
        $templateUrl = $this->url.'/templates';
        $this->actingAs($reader)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->put($this->url, $this->overrides())->assertForbidden();
        $this->post($templateUrl, $data)->assertForbidden();

        DB::table('role_permissions')->where('role_id', $role)->delete();
        $grant(Permission::MANAGE_BRANCH_SETTINGS);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', true));
        $this->post($templateUrl, $data)->assertRedirect();
        $this->post($templateUrl, $data)->assertSessionHasErrorsIn('template', 'code');
        $this->assertDatabaseHas('document_templates', [...$data, 'clinic_id' => 50, 'is_active' => true]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'document_template.created', 'clinic_id' => 50]);
        $id = DB::table('document_templates')->where('clinic_id', 50)->value('id');
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('templates.0.code', $data['code']));
        $this->put($this->url, $this->overrides(['print_template_id' => $id, 'invoice_due_days' => 366]))->assertSessionHasErrors('invoice_due_days');
        $this->put($this->url, $this->overrides(['print_template_id' => $id, 'invoice_due_days' => 365]))->assertRedirect();
        $this->assertDatabaseHas('branch_settings', ['print_template_id' => $id, 'invoice_due_days' => 365]);

        DB::table('document_templates')->where('id', $id)->update(['is_active' => false]);
        $this->put($this->url, $this->overrides())->assertRedirect();
        $this->put($this->url, $this->overrides(['print_template_id' => $id]))->assertSessionHasErrors('print_template_id');
    }

    public function test_existing_template_reference_survives_catalog_upgrade(): void
    {
        $migration = require database_path('migrations/clinics/2026_11_29_140000_harden_branch_settings_and_document_templates.php');
        // Later migrations add columns and triggers on top, so they are rolled back first, as a real rollback would.
        $later = array_map(fn (string $name) => require database_path('migrations/clinics/'.$name.'.php'), [
            '2026_12_23_200000_restrict_branch_print_templates', '2026_12_23_190000_extend_document_templates',
        ]);
        foreach ($later as $newer) {
            $newer->down();
        }
        $migration->down();
        $id = DB::table('document_templates')->insertGetId(['clinic_id' => 50, 'name' => 'Existing template']);
        DB::table('branch_settings')->insert(['clinic_id' => 50, 'branch_id' => $this->branch, 'print_template_id' => $id]);
        $migration->up();
        foreach (array_reverse($later) as $newer) {
            $newer->up();
        }

        $this->assertDatabaseHas('document_templates', ['id' => $id, 'code' => 'legacy-'.$id, 'is_active' => true]);
        $this->assertDatabaseHas('branch_settings', ['branch_id' => $this->branch, 'print_template_id' => $id]);
    }

    public function test_valid_create_and_update_are_audited_with_the_changed_settings(): void
    {
        $this->actingAs($this->owner)->put($this->url, $this->overrides(['booking_buffer_minutes' => 10]))->assertSessionHasNoErrors();
        $this->put($this->url, $this->overrides(['booking_buffer_minutes' => 15, 'online_booking_enabled' => false]))->assertSessionHasNoErrors();

        $logs = DB::table('audit_logs')->where('action', 'branch.settings_updated')->where('clinic_id', 50)->orderBy('id')->pluck('id');
        $this->assertCount(2, $logs);
        $changes = DB::table('audit_log_changes')->where('audit_log_id', $logs->last())->orderBy('field')
            ->get(['field', 'old_value', 'new_value'])->map(fn ($row): array => array_values((array) $row))->all();
        $this->assertSame([['booking_buffer_minutes', '10', '15'], ['online_booking_enabled', null, 'false']], $changes);
    }

    public function test_a_branch_cannot_use_another_branchs_template(): void
    {
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second']);
        $theirs = DocumentTemplate::factory()->create(['clinic_id' => 50, 'branch_id' => $other, 'title' => 'Theirs'])->id;
        $mine = DocumentTemplate::factory()->create(['clinic_id' => 50, 'branch_id' => $this->branch, 'title' => 'Mine'])->id;
        $shared = DocumentTemplate::factory()->create(['clinic_id' => 50, 'title' => 'Shared'])->id;
        $this->actingAs($this->owner)->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->where('templates', fn (Collection $templates) => $templates->pluck('id')->sort()->values()->all() === [$mine, $shared]));
        $this->put($this->url, $this->overrides(['print_template_id' => $theirs]))->assertSessionHasErrors('print_template_id');
        $this->rejects(fn () => DB::table('branch_settings')->insert(['clinic_id' => 50, 'branch_id' => $this->branch, 'print_template_id' => $theirs]));
        $this->put($this->url, $this->overrides(['print_template_id' => $mine]))->assertSessionHasNoErrors();
        $this->rejects(fn () => DB::table('branch_settings')->where('branch_id', $this->branch)->update(['print_template_id' => $theirs]));
        $this->assertDatabaseHas('branch_settings', ['branch_id' => $this->branch, 'print_template_id' => $mine]);
    }

    public function test_another_clinic_and_an_unauthorised_user_cannot_read_or_change_a_row(): void
    {
        BranchSetting::factory()->create(['clinic_id' => 50, 'branch_id' => $this->branch, 'invoice_due_days' => 7]);
        $wrongClinic = str_replace('clinics/50', 'clinics/51', $this->url);
        $this->actingAs($this->owner)->get($wrongClinic)->assertNotFound();
        $this->put($wrongClinic, $this->overrides())->assertNotFound();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get($this->url)->assertForbidden();
        $this->put($this->url, $this->overrides())->assertForbidden();
        $this->assertDatabaseHas('branch_settings', ['branch_id' => $this->branch, 'invoice_due_days' => 7]);
    }

    /** @param \Closure(): mixed $operation */
    private function rejects(\Closure $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('The database accepted an invalid branch setting.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function overrides(array $changes = []): array
    {
        return array_replace(array_fill_keys(BranchSetting::OVERRIDES, null), $changes);
    }
}

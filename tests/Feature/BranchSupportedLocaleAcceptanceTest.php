<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Table 104, sheet step 6: a valid create succeeds and is audited; another clinic's branch is neither linked, read
 * nor changed. Access is the flat platform-wide permission (owner's Step 2 decision), so "a user without that
 * branch" is a user without the permission.
 */
class BranchSupportedLocaleAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $branch;

    private int $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('locales')->insertOrIgnore([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        foreach ([50, 51] as $clinic) {
            DB::table('clinic_supported_locales')->insert(['clinic_id' => $clinic, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false]);
        }
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main']);
        $this->otherBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'MAIN', 'name' => 'Other']);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    private function url(int $clinic, int $branch): string
    {
        return "/platform/tenants/clinics/{$clinic}/branches/{$branch}/supported-locales";
    }

    public function test_a_valid_override_is_saved_and_audited_by_the_signed_actor(): void
    {
        $this->actingAs($this->owner);
        $url = $this->url(50, $this->branch).'/fa-AF';
        $this->put($url, ['action' => 'disable'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('branch_supported_locales', ['branch_id' => $this->branch, 'locale_code' => 'fa-AF', 'is_enabled' => false]);
        $this->put($url, ['action' => 'enable'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('branch_supported_locales', ['clinic_id' => 50, 'branch_id' => $this->branch, 'locale_code' => 'fa-AF', 'is_enabled' => true]);

        $logs = AuditLog::where('entity_type', 'branch_supported_locale')->get()->keyBy('action');
        $this->assertEqualsCanonicalizing(['branch.locale_disabled', 'branch.locale_enabled'], $logs->keys()->all());
        foreach ($logs as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertSame($this->branch.':fa-AF', (string) $log->entity_id);
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log), 'The audit entry is signed.');
        }
    }

    public function test_another_clinics_branch_is_not_linked_read_or_changed(): void
    {
        $this->actingAs($this->owner);

        // Clinic 50 cannot be joined to clinic 51's branch, for reading or writing.
        $this->get($this->url(50, $this->otherBranch))->assertNotFound();
        $this->put($this->url(50, $this->otherBranch).'/fa-AF', ['action' => 'disable'])->assertNotFound();
        // A request cannot name another clinic or branch in its body.
        $this->put($this->url(50, $this->branch).'/fa-AF', ['action' => 'disable', 'clinic_id' => 51, 'branch_id' => $this->otherBranch])
            ->assertSessionHasErrors(['clinic_id', 'branch_id']);

        $this->assertDatabaseCount('branch_supported_locales', 0);
        $this->assertSame(0, AuditLog::where('entity_type', 'branch_supported_locale')->count());
    }

    public function test_a_user_without_the_permission_cannot_read_or_change(): void
    {
        $url = $this->url(50, $this->branch);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertForbidden();
        $this->put($url.'/fa-AF', ['action' => 'disable'])->assertForbidden();
        $this->assertDatabaseCount('branch_supported_locales', 0);
    }
}

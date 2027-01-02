<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** audit_logs: the branch key, how events get their branch, and the clinic timeline. */
class AuditLogBranchTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/audit-logs';

    private User $actor;

    private int $branch;

    private int $otherBranch;

    private int $foreignBranch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_CLINIC_AUDIT_LOGS)->value('id')]);
        $this->branch = (int) DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        // A second branch of the same clinic where the administrator has no membership.
        $this->otherBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->foreignBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'AWAY', 'name' => 'Away', 'status' => 'draft']);
    }

    private function trail(): AuditTrail
    {
        return app(AuditTrail::class);
    }

    public function test_an_event_takes_its_branch_from_the_call_or_the_route_of_its_own_clinic(): void
    {
        Route::post('/_audit-test/{branch}', fn () => $this->trail()->record('test.routed', 'test', 1, clinicId: request()->integer('clinic') ?: null));

        $own = $this->post("/_audit-test/{$this->branch}", ['clinic' => 50])->getContent();
        $foreign = $this->post("/_audit-test/{$this->foreignBranch}", ['clinic' => 50])->getContent();
        $noClinic = $this->post("/_audit-test/{$this->branch}")->getContent();
        $explicit = $this->trail()->record('test.explicit', 'test', 1, clinicId: 50, branchId: $this->otherBranch);

        $this->assertSame($this->branch, (int) AuditLog::query()->findOrFail($own)->getAttribute('branch_id'));
        $this->assertNull(AuditLog::query()->findOrFail($foreign)->getAttribute('branch_id'));
        $this->assertNull(AuditLog::query()->findOrFail($noClinic)->getAttribute('branch_id'));
        $this->assertSame($this->otherBranch, (int) AuditLog::query()->findOrFail($explicit)->getAttribute('branch_id'));
    }

    public function test_the_database_refuses_a_branch_outside_the_clinic_and_keeps_audited_branches(): void
    {
        foreach ([[50, $this->foreignBranch], [null, $this->branch], [50, 999999]] as [$clinic, $branch]) {
            try {
                $this->trail()->record('test.refused', 'test', 1, clinicId: $clinic, branchId: $branch);
                $this->fail('The database accepted a branch outside the clinic.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Audit branch does not belong to the clinic', $exception->getMessage());
            }
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'test.refused']);

        $this->trail()->record('test.kept', 'test', 1, clinicId: 50, branchId: $this->otherBranch);
        foreach ([
            fn () => DB::table('clinic_branches')->where('id', $this->otherBranch)->delete(),
            fn () => DB::table('clinic_branches')->where('id', $this->otherBranch)->update(['clinic_id' => 51]),
            fn () => DB::table('audit_logs')->where('action', 'test.kept')->update(['branch_id' => $this->branch]),
            fn () => DB::table('audit_logs')->where('action', 'test.kept')->delete(),
        ] as $write) {
            try {
                $write();
                $this->fail('A protected row was changed.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_signatures_cover_the_branch_and_events_without_one_sign_as_before(): void
    {
        $plain = AuditLog::query()->findOrFail($this->trail()->record('test.plain', 'test', 1, clinicId: 50));
        $branched = AuditLog::query()->findOrFail($this->trail()->record('test.branched', 'test', 1, clinicId: 50, branchId: $this->branch));

        // The payload events were signed with before audit_logs had a branch.
        $before = ['id' => $plain->getKey(), 'occurred_at' => $plain->getRawOriginal('occurred_at'), 'actor_id' => null,
            'action' => 'test.plain', 'entity_type' => 'test', 'entity_id' => '1', 'clinic_id' => 50,
            'result' => 'success', 'source' => 'web', 'scope' => 'platform'];
        $this->assertSame(hash_hmac('sha256', (string) json_encode($before), (string) (config('audit.key') ?: config('app.key'))), $plain->getRawOriginal('integrity_hash'));
        $this->assertTrue($this->trail()->verify($plain));
        $this->assertTrue($this->trail()->verify($branched));

        foreach ([$this->otherBranch, null] as $altered) {
            $branched->setRawAttributes([...$branched->getAttributes(), 'branch_id' => $altered], true);
            $this->assertFalse($this->trail()->verify($branched));
        }
    }

    public function test_a_clinic_administrator_reads_only_their_clinic_and_branches(): void
    {
        $this->trail()->record('test.own_branch', 'test', 1, $this->actor, clinicId: 50, branchId: $this->branch);
        $this->trail()->record('test.clinic_wide', 'test', 1, $this->actor, clinicId: 50);
        $this->trail()->record('test.other_branch', 'test', 1, $this->actor, clinicId: 50, branchId: $this->otherBranch);
        $this->trail()->record('test.other_clinic', 'test', 1, $this->actor, clinicId: 51, branchId: $this->foreignBranch);
        $this->trail()->record('test.platform', 'test', 1, clinicId: 50);

        $this->get(self::URL)->assertRedirect(route('login'));
        $this->actingAs($this->actor)->get(self::URL.'?sort=action&direction=asc&clinic_id=51')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page
                ->component('clinic/audit-logs/index')
                ->where('logs.total', 2)
                ->where('actions', ['test.clinic_wide', 'test.own_branch'])
                ->where('logs.data.1.branch_id', $this->branch)
                ->where('logs.data.1.integrity_valid', true)
                ->missing('logs.data.0.integrity_hash')
                ->has('branches', 1));
        $this->get(self::URL.'?branch_id='.$this->branch)->assertInertia(fn (Assert $page) => $page->where('logs.total', 1));
        $this->get(self::URL.'?branch_id='.$this->otherBranch)->assertForbidden();
        $this->get(self::URL.'?branch_id='.$this->foreignBranch)->assertForbidden();
        $this->get('/clinic/51/audit-logs')->assertForbidden();
        $this->post(self::URL)->assertMethodNotAllowed();
    }

    public function test_the_timeline_needs_the_permission_and_the_administrator_role(): void
    {
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden();

        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_CLINIC_AUDIT_LOGS)->value('id'))->delete();
        $this->actingAs($this->actor)->get(self::URL)->assertForbidden();
    }

    public function test_the_platform_timeline_filters_by_branch(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->trail()->record('test.platform', 'test', 1, $owner, clinicId: 50, branchId: $this->branch);
        $this->trail()->record('test.platform', 'test', 2, $owner, clinicId: 50);

        $this->actingAs($owner)->get('/platform/security/audit-logs?branch_id='.$this->branch)
            ->assertInertia(fn (Assert $page) => $page->where('logs.total', 1)->where('logs.data.0.branch_id', $this->branch));
    }
}

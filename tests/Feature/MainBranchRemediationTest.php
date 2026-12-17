<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MainBranchRemediationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        foreach ([50, 51, 52, 53] as $id) {
            $this->ensureClinic($id);
        }
        DB::table('clinic_branches')->insert(['clinic_id' => 52, 'code' => 'ONE', 'name' => 'One', 'is_main_branch' => false]);
        DB::table('clinics')->where('id', 53)->update(['status' => 'closed']);
    }

    public function test_preview_and_refusals_change_nothing(): void
    {
        $command = 'clinics:remediate-main-branches';

        $this->artisan($command)->expectsOutput('2 clinic(s) would receive a draft MAIN branch. No records changed.')->assertSuccessful();
        $this->artisan($command, ['--apply' => true, '--actor' => $this->owner->id])->assertFailed();
        $this->artisan($command, ['--apply' => true, '--clinic' => [50]])->assertFailed();
        $this->artisan($command, ['--apply' => true, '--clinic' => [50], '--actor' => User::factory()->create()->id])->assertFailed();
        $this->artisan($command, ['--apply' => true, '--clinic' => [50], '--actor' => $this->owner->id])
            ->expectsConfirmation('Create 1 draft main branch(es)?', 'no')->assertSuccessful();

        $this->assertDatabaseCount('clinic_branches', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_apply_is_scoped_audited_and_idempotent(): void
    {
        $options = ['--apply' => true, '--clinic' => [50, 52, 53], '--actor' => $this->owner->id];

        $this->artisan('clinics:remediate-main-branches', $options)
            ->expectsConfirmation('Create 1 draft main branch(es)?', 'yes')->assertSuccessful();
        $this->artisan('clinics:remediate-main-branches', $options)
            ->expectsConfirmation('Create 0 draft main branch(es)?', 'yes')
            ->expectsOutput('0 draft main branch(es) created.')->assertSuccessful();

        $this->assertDatabaseHas('clinic_branches', ['clinic_id' => 50, 'code' => 'MAIN', 'status' => 'draft', 'is_main_branch' => true,
            'country_iso2' => null, 'legal_entity_id' => null]);
        // Unnamed, already branched and closed clinics are left alone.
        $this->assertSame([50, 52], DB::table('clinic_branches')->orderBy('clinic_id')->pluck('clinic_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'branch.created', 'source' => 'console', 'actor_id' => $this->owner->id, 'clinic_id' => 50])->count());
    }
}

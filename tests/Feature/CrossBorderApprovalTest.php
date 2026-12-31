<?php

namespace Tests\Feature;

use App\Models\CrossBorderAccess\CrossBorderAccessApproval;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\Clinics\DemoCrossBorderApprovalSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CrossBorderApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/cross-border-approvals';

    private User $owner;

    private User $submitter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2040-01-10 08:00:00', 'UTC'));
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('countries')->insertOrIgnore([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
        ]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        app(PermissionCatalog::class)->sync(true);
        $this->submitter = $this->userWith(Permission::SUBMIT_CROSS_BORDER_APPROVALS);
    }

    public function test_submit_then_another_person_approves_and_revokes(): void
    {
        $row = $this->submit();
        $this->assertSame(['pending', $this->submitter->id, null], [$row->approval_status, (int) $row->requested_by, $row->approved_by]);

        $this->actingAs($this->owner);
        $this->decide($row->id, 'revoked')->assertSessionHasErrors('decision');
        $this->decide($row->id, 'approved')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cross_border_access_approvals', ['id' => $row->id, 'approval_status' => 'approved', 'approved_by' => $this->owner->id]);
        $this->decide($row->id, 'denied')->assertSessionHasErrors('decision');
        $this->decide($row->id, 'revoked')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cross_border_access_approvals', ['id' => $row->id, 'approval_status' => 'revoked', 'approved_by' => $this->owner->id]);
        $this->decide($row->id, 'approved')->assertSessionHasErrors('decision');
        foreach (['submitted', 'approved', 'revoked'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.cross_border_'.$event, 'clinic_id' => 50]);
        }
    }

    public function test_decision_rules(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->payload())->assertSessionHasNoErrors();
        $own = CrossBorderAccessApproval::query()->sole();
        $this->decide($own->id, 'approved')->assertSessionHasErrors('decision');
        $this->decide($own->id, 'denied')->assertSessionHasErrors('decision');

        $first = $this->submit();
        $overlap = $this->submit(['valid_from' => '2040-02-15T00:00', 'valid_to' => '2040-04-01T00:00']);
        $reverse = $this->submit(['source_country_code' => 'PK', 'destination_country_code' => 'AF']);
        $this->actingAs($this->owner);
        $this->decide($first->id, 'approved')->assertSessionHasNoErrors();
        $this->decide($overlap->id, 'approved')->assertSessionHasErrors('decision');
        $this->decide($reverse->id, 'approved')->assertSessionHasNoErrors();
        $this->patch(str_replace('/50/', '/51/', self::URL)."/{$overlap->id}/decision", ['decision' => 'denied'])->assertNotFound();

        $this->travelTo(Carbon::parse('2040-05-01 00:00:00', 'UTC'));
        $this->decide($overlap->id, 'approved')->assertSessionHasErrors('decision');
        $this->decide($overlap->id, 'denied')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cross_border_access_approvals', ['id' => $overlap->id, 'approval_status' => 'denied', 'approved_by' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.cross_border_denied', 'actor_id' => $this->owner->id]);
    }

    public function test_validation_and_closed_clinic(): void
    {
        $pending = $this->submit();
        $this->actingAs($this->submitter);
        foreach ([
            'destination_country_code' => ['destination_country_code' => 'AF'],
            'source_country_code' => ['source_country_code' => 'ZZ'],
            'purpose' => ['purpose' => '   '],
            'legal_basis_ref' => ['legal_basis_ref' => str_repeat('a', 161)],
            'valid_to' => ['valid_to' => '2039-01-01T00:00'],
            'approval_status' => ['approval_status' => 'approved'],
            'approved_by' => ['approved_by' => $this->owner->id],
        ] as $field => $override) {
            $this->post(self::URL, $this->payload($override))->assertSessionHasErrors($field);
        }

        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->post(self::URL, $this->payload())->assertSessionHasErrors('decision');
        $this->actingAs($this->owner);
        $this->decide($pending->id, 'approved')->assertSessionHasErrors('decision');
        $this->decide($pending->id, 'denied')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('cross_border_access_approvals', 1);
    }

    public function test_permissions_listing_and_account_protection(): void
    {
        $row = $this->submit(['purpose' => 'Specialist referral']);
        $this->actingAs($this->submitter);
        $this->decide($row->id, 'approved')->assertForbidden();
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden();

        $viewer = $this->userWith(Permission::VIEW_CROSS_BORDER_APPROVALS);
        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canSubmit', false)->where('canDecide', false)->has('approvals.data', 1));
        $this->post(self::URL, $this->payload())->assertForbidden();

        $this->get(self::URL.'?q=referral&status=pending&source=AF&validity=upcoming&sort=valid_from')
            ->assertInertia(fn (Assert $page) => $page->has('approvals.data', 1));
        $this->get(self::URL.'?status=approved')->assertInertia(fn (Assert $page) => $page->has('approvals.data', 0));
        $this->get(str_replace('/50/', '/51/', self::URL))->assertInertia(fn (Assert $page) => $page->has('approvals.data', 0));

        $this->actingAs($this->submitter)->delete('/settings/profile', ['password' => 'password'])->assertRedirect(route('home'));
        $this->assertFalse($this->submitter->fresh()->is_active);
        $this->assertDatabaseHas('cross_border_access_approvals', ['requested_by' => $this->submitter->id]);
    }

    public function test_database_guards_the_record(): void
    {
        $row = [
            'clinic_id' => 50, 'source_country_code' => 'AF', 'destination_country_code' => 'PK', 'purpose' => 'Care',
            'legal_basis_ref' => 'POL-1', 'approval_status' => 'pending', 'requested_by' => $this->submitter->id,
            'valid_from' => '2040-02-01 00:00:00', 'valid_to' => '2040-03-01 00:00:00',
        ];
        $id = DB::table('cross_border_access_approvals')->insertGetId($row);
        $update = fn (array $values) => fn () => DB::table('cross_border_access_approvals')->where('id', $id)->update($values);

        $invalid = [
            'born approved' => fn () => DB::table('cross_border_access_approvals')->insert([...$row, 'approval_status' => 'approved', 'approved_by' => $this->owner->id]),
            'same country' => fn () => DB::table('cross_border_access_approvals')->insert([...$row, 'destination_country_code' => 'AF']),
            'reversed window' => fn () => DB::table('cross_border_access_approvals')->insert([...$row, 'valid_to' => '2040-01-01 00:00:00']),
            'edited' => $update(['purpose' => 'Other']),
            'self approved' => $update(['approval_status' => 'approved', 'approved_by' => $this->submitter->id]),
            'approved by nobody' => $update(['approval_status' => 'approved']),
            'skipped to revoked' => $update(['approval_status' => 'revoked', 'approved_by' => $this->owner->id]),
            'deleted' => fn () => DB::table('cross_border_access_approvals')->delete(),
        ];
        foreach ($invalid as $case => $write) {
            try {
                DB::transaction($write);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->assertDatabaseCount('cross_border_access_approvals', 1);
            }
        }

        $update(['approval_status' => 'approved', 'approved_by' => $this->owner->id])();
        $second = DB::table('cross_border_access_approvals')->insertGetId($row);
        $this->expectException(QueryException::class);
        DB::table('cross_border_access_approvals')->where('id', $second)->update(['approval_status' => 'approved', 'approved_by' => $this->owner->id]);
    }

    public function test_audit_failure_rolls_back_the_request_and_the_decision(): void
    {
        $row = $this->submit();
        DB::statement("CREATE TRIGGER fail_cross_border BEFORE INSERT ON audit_logs WHEN NEW.action LIKE 'clinic.cross_border_%' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");

        $this->actingAs($this->submitter)->post(self::URL, $this->payload())->assertStatus(500);
        $this->assertDatabaseCount('cross_border_access_approvals', 1);
        $this->actingAs($this->owner);
        $this->decide($row->id, 'approved')->assertStatus(500);
        $this->assertDatabaseHas('cross_border_access_approvals', ['id' => $row->id, 'approval_status' => 'pending', 'approved_by' => null]);
    }

    public function test_country_indexes_exist_and_roll_back(): void
    {
        $migration = require database_path('migrations/patients/2026_12_31_235900_index_cross_border_approval_countries.php');
        $indexes = ['cross_border_approvals_source_idx', 'cross_border_approvals_destination_idx'];
        foreach ($indexes as $index) {
            $this->assertTrue(Schema::hasIndex('cross_border_access_approvals', $index));
        }
        $migration->down();
        foreach ($indexes as $index) {
            $this->assertFalse(Schema::hasIndex('cross_border_access_approvals', $index));
        }
        $migration->up();
        $this->assertTrue(Schema::hasIndex('cross_border_access_approvals', ['source_country_code']));
    }

    public function test_factory_makes_a_pending_request(): void
    {
        $row = CrossBorderAccessApproval::factory()->create(['clinic_id' => 50, 'requested_by' => $this->submitter->id]);

        $this->assertSame(['pending', null], [$row->fresh()->approval_status, $row->fresh()->approved_by]);
    }

    public function test_demo_seeder_submits_one_pending_request_per_demo_clinic(): void
    {
        $this->seed(DemoCrossBorderApprovalSeeder::class);
        $this->assertDatabaseCount('cross_border_access_approvals', 0);

        DB::table('clinics')->where('id', 50)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoCrossBorderApprovalSeeder::class);
        $this->seed(DemoCrossBorderApprovalSeeder::class);

        $this->assertDatabaseCount('cross_border_access_approvals', 1);
        $this->assertDatabaseHas('cross_border_access_approvals', ['clinic_id' => 50, 'approval_status' => 'pending', 'requested_by' => $this->owner->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.cross_border_submitted', 'clinic_id' => 50]);
    }

    private function userWith(string $permission): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'cb_'.$user->id, 'name' => 'Role '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', $permission)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);

        return $user;
    }

    /** @param array<string, mixed> $override */
    private function payload(array $override = []): array
    {
        return [...[
            'source_country_code' => 'AF', 'destination_country_code' => 'PK', 'purpose' => 'Care coordination',
            'legal_basis_ref' => 'POL-1', 'valid_from' => '2040-02-01T00:00', 'valid_to' => '2040-03-01T00:00',
        ], ...$override];
    }

    /** @param array<string, mixed> $override */
    private function submit(array $override = []): CrossBorderAccessApproval
    {
        $this->actingAs($this->submitter)->post(self::URL, $this->payload($override))->assertSessionHasNoErrors();

        return CrossBorderAccessApproval::query()->latest('id')->firstOrFail();
    }

    private function decide(int $id, string $decision)
    {
        return $this->patch(self::URL."/{$id}/decision", ['decision' => $decision]);
    }
}

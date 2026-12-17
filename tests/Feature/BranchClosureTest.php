<?php

namespace Tests\Feature;

use App\Models\Branches\BranchClosure;
use App\Models\Clinics\Clinic;
use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Services\Clinics\BranchClosureService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** T02.06 branch_closures: database rules, service, listing and HTTP access. */
class BranchClosureTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $branch;

    private int $other;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2040-01-10 08:00:00', 'UTC'));
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main', 'time_zone' => 'Asia/Kabul']);
        $this->other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second', 'time_zone' => 'Asia/Kabul']);
        $this->url = "/platform/tenants/clinics/50/branches/{$this->branch}/closures";
    }

    private function row(array $override = []): array
    {
        return array_merge([
            'clinic_id' => 50, 'branch_id' => $this->branch, 'starts_at' => '2040-02-01 08:00:00',
            'ends_at' => '2040-02-01 12:00:00', 'reason' => 'Renovation', 'created_by' => $this->owner->id,
        ], $override);
    }

    private function insert(array $override = []): int
    {
        return DB::table('branch_closures')->insertGetId($this->row($override));
    }

    private function rejects(array $override, string $why): void
    {
        try {
            $this->insert($override);
            $this->fail("Accepted: {$why}");
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function service(): BranchClosureService
    {
        return app(BranchClosureService::class);
    }

    private function create(array $input, ?int $branch = null): BranchClosure
    {
        return $this->service()->create($this->owner, Clinic::findOrFail(50), ClinicBranch::findOrFail($branch ?? $this->branch), $input);
    }

    private function input(string $start = '2040-03-01T09:00', string $end = '2040-03-01T13:00', string $reason = 'Maintenance'): array
    {
        return ['starts_at' => $start, 'ends_at' => $end, 'reason' => $reason];
    }

    public function test_the_table_has_exactly_the_approved_columns(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(branch_closures)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'starts_at', 'ends_at', 'reason', 'created_by', 'created_at'], $columns);
        $id = $this->insert();
        $this->assertNotNull(DB::table('branch_closures')->where('id', $id)->value('created_at'));
    }

    public function test_the_database_rejects_invalid_rows(): void
    {
        $this->rejects(['clinic_id' => 999], 'unknown clinic');
        $this->rejects(['branch_id' => 999], 'unknown branch');
        $this->rejects(['created_by' => 999], 'unknown creator');
        $this->rejects(['clinic_id' => 51], 'branch of another clinic');
        $this->rejects(['reason' => null], 'null reason');
        $this->rejects(['starts_at' => null], 'null start');
        $this->rejects(['starts_at' => '2040-02-01T08:00:00'], 'bad format');
        $this->rejects(['starts_at' => '2040-02-30 08:00:00', 'ends_at' => '2040-03-02 08:00:00'], 'invalid calendar date');
        $this->rejects(['ends_at' => '2040-02-01 08:00:00'], 'equal start and end');
        $this->rejects(['ends_at' => '2040-02-01 07:00:00'], 'end before start');
        $this->rejects(['reason' => ''], 'blank reason');
        $this->rejects(['reason' => "  \t\n "], 'whitespace reason');
        $this->rejects(['reason' => str_repeat('a', 501)], 'long reason');
        $this->assertSame(0, DB::table('branch_closures')->count());
        $this->insert(['reason' => str_repeat('ب', 500)]);
        $this->assertSame(1, DB::table('branch_closures')->count());
    }

    public function test_the_database_rejects_overlap_but_allows_adjacent_overnight_and_other_branches(): void
    {
        $this->insert();
        $this->rejects(['starts_at' => '2040-02-01 10:00:00', 'ends_at' => '2040-02-01 14:00:00'], 'partial overlap');
        $this->rejects(['starts_at' => '2040-02-01 06:00:00', 'ends_at' => '2040-02-01 13:00:00'], 'contains existing');
        $this->rejects(['starts_at' => '2040-02-01 09:00:00', 'ends_at' => '2040-02-01 10:00:00'], 'inside existing');
        $this->rejects([], 'identical period');
        $this->insert(['starts_at' => '2040-02-01 12:00:00', 'ends_at' => '2040-02-01 13:00:00']);
        $this->insert(['starts_at' => '2040-02-01 20:00:00', 'ends_at' => '2040-02-02 04:00:00']);
        $this->insert(['starts_at' => '2040-02-10 00:00:00', 'ends_at' => '2040-02-14 00:00:00']);
        $this->insert(['branch_id' => $this->other, 'starts_at' => '2040-02-01 08:00:00', 'ends_at' => '2040-02-01 12:00:00']);
        $this->assertSame(5, DB::table('branch_closures')->count());
    }

    public function test_identity_is_immutable_started_closures_are_frozen_and_nothing_is_deleted(): void
    {
        $future = $this->insert();
        foreach (['clinic_id' => 51, 'branch_id' => $this->other, 'created_by' => User::factory()->create()->id, 'created_at' => '2001-01-01 00:00:00'] as $column => $value) {
            try {
                DB::table('branch_closures')->where('id', $future)->update([$column => $value]);
                $this->fail("Changed {$column}");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
        DB::table('branch_closures')->where('id', $future)->update(['reason' => 'Moved', 'starts_at' => '2040-02-02 08:00:00', 'ends_at' => '2040-02-02 12:00:00']);

        $started = $this->insert(['starts_at' => '2020-12-01 00:00:00', 'ends_at' => '2020-12-02 00:00:00']);
        try {
            DB::table('branch_closures')->where('id', $started)->update(['reason' => 'Edited history']);
            $this->fail('Edited a completed closure');
        } catch (QueryException) {
            $this->assertSame('Renovation', DB::table('branch_closures')->where('id', $started)->value('reason'));
        }
        try {
            DB::table('branch_closures')->where('id', $future)->delete();
            $this->fail('Deleted');
        } catch (QueryException) {
            $this->assertSame(2, DB::table('branch_closures')->count());
        }
    }

    public function test_a_future_closure_cannot_be_moved_into_the_past_and_insert_or_replace_is_blocked(): void
    {
        $id = $this->insert();
        try {
            DB::table('branch_closures')->where('id', $id)->update(['starts_at' => '2020-12-01 00:00:00', 'ends_at' => '2020-12-01 05:00:00']);
            $this->fail('Moved into the past');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
        $this->expectException(QueryException::class);
        DB::statement('INSERT OR REPLACE INTO branch_closures (id, clinic_id, branch_id, starts_at, ends_at, reason, created_by) VALUES (?, 50, ?, ?, ?, ?, ?)', [
            $id, $this->branch, '2040-05-01 00:00:00', '2040-05-02 00:00:00', 'Replaced', $this->owner->id,
        ]);
    }

    public function test_parent_rows_cannot_be_deleted_while_closures_exist(): void
    {
        $this->insert();
        foreach ([['clinic_branches', $this->branch], ['users', $this->owner->id]] as [$table, $id]) {
            try {
                DB::table($table)->where('id', $id)->delete();
                $this->fail("Deleted from {$table}");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_the_model_refuses_deletes_and_identity_changes(): void
    {
        $closure = $this->create($this->input());
        $closure->clinic_id = 51;
        try {
            $closure->save();
            $this->fail('Changed the clinic');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        $this->expectException(LogicException::class);
        BranchClosure::findOrFail($closure->id)->delete();
    }

    public function test_create_converts_branch_time_to_utc_and_audits(): void
    {
        $closure = $this->create($this->input('2040-03-01T09:00', '2040-03-02T13:30'));
        $row = DB::table('branch_closures')->where('id', $closure->id)->first();
        $this->assertSame('2040-03-01 04:30:00', $row->starts_at);
        $this->assertSame('2040-03-02 09:00:00', $row->ends_at);
        $this->assertSame($this->owner->id, $row->created_by);
        $this->assertSame(50, $row->clinic_id);
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'branch.closure_created', 'clinic_id' => 50, 'entity_id' => (string) $closure->id])->count());
        $this->assertStringNotContainsString('Maintenance', DB::table('audit_logs')->get()->toJson());
        $this->create($this->input('2040-03-02T13:30', '2040-03-02T15:00'));
        $this->create($this->input('2040-03-01T09:00', '2040-03-01T13:00'), $this->other);
    }

    public function test_service_rules_past_period_overlap_and_time_zone(): void
    {
        foreach ([
            'starts_at' => $this->input('2040-01-10T12:00', '2040-01-10T14:00'),
            'ends_at' => $this->input('2040-03-01T09:00', '2040-03-01T09:00'),
        ] as $field => $input) {
            try {
                $this->create($input);
                $this->fail("Accepted {$field}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
        // 08:00 UTC is 12:30 in Kabul, so 12:30 local is "now" and still allowed.
        $this->create($this->input('2040-01-10T12:30', '2040-01-10T14:00'));
        $this->create($this->input());
        foreach ([['2040-03-01T10:00', '2040-03-01T11:00'], ['2040-03-01T08:00', '2040-03-01T14:00'], ['2040-03-01T09:00', '2040-03-01T13:00']] as [$s, $e]) {
            try {
                $this->create($this->input($s, $e));
                $this->fail('Accepted overlap');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('starts_at', $error->errors());
            }
        }
        DB::table('clinic_branches')->where('id', $this->other)->update(['time_zone' => null]);
        $this->expectException(ValidationException::class);
        $this->create($this->input('2040-04-01T09:00', '2040-04-01T10:00'), $this->other);
    }

    public function test_daylight_saving_gaps_and_repeats_are_refused(): void
    {
        DB::table('clinic_branches')->where('id', $this->other)->update(['time_zone' => 'America/New_York']);
        foreach (['2040-03-11T02:30', '2040-11-04T01:30'] as $time) {
            try {
                $this->create($this->input($time, '2040-12-31T10:00'), $this->other);
                $this->fail("Accepted {$time}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('starts_at', $e->errors());
            }
        }
        $closure = $this->create($this->input('2040-03-11T03:30', '2040-03-11T05:00'), $this->other);
        $this->assertSame('2040-03-11 07:30:00', DB::table('branch_closures')->where('id', $closure->id)->value('starts_at'));
    }

    public function test_update_changes_future_closures_only_and_unchanged_saves_are_silent(): void
    {
        $closure = $this->create($this->input());
        $update = fn (BranchClosure $c, array $input) => $this->service()->update($this->owner, Clinic::findOrFail(50), ClinicBranch::findOrFail($this->branch), $c, $input);

        $update($closure, $this->input());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'branch.closure_updated')->count());
        $update($closure, $this->input('2040-03-02T09:00', '2040-03-02T12:00', 'New reason'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'branch.closure_updated')->count());
        $this->assertSame('New reason', DB::table('branch_closures')->where('id', $closure->id)->value('reason'));

        $this->create($this->input('2040-03-03T09:00', '2040-03-03T12:00'));
        try {
            $update($closure, $this->input('2040-03-03T10:00', '2040-03-03T11:00'));
            $this->fail('Accepted overlap on update');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('starts_at', $e->errors());
        }

        $this->travelTo(Carbon::parse('2040-03-02 05:00:00', 'UTC'));
        try {
            $update($closure, $this->input('2040-03-05T09:00', '2040-03-05T12:00'));
            $this->fail('Changed a started closure');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
    }

    public function test_closed_branch_or_clinic_is_frozen(): void
    {
        DB::table('clinic_branches')->where('id', $this->other)->update(['status' => 'closed']);
        try {
            $this->create($this->input(), $this->other);
            $this->fail('Changed a closed branch');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->expectException(ValidationException::class);
        $this->create($this->input());
    }

    public function test_http_create_update_validation_scope_and_no_delete_route(): void
    {
        $this->actingAs($this->owner);
        $this->post($this->url, $this->input())->assertSessionHasNoErrors();
        $id = DB::table('branch_closures')->value('id');
        $this->put("{$this->url}/{$id}", $this->input('2040-03-05T09:00', '2040-03-05T10:00', 'Edited'))->assertSessionHasNoErrors();
        $this->assertSame('Edited', DB::table('branch_closures')->where('id', $id)->value('reason'));

        $this->postJson($this->url, $this->input() + ['created_by' => 999])->assertUnprocessable()->assertJsonValidationErrors('created_by');
        $this->postJson($this->url, $this->input() + ['clinic_id' => 51])->assertUnprocessable()->assertJsonValidationErrors('clinic_id');
        $this->postJson($this->url, ['starts_at' => '2040-03-09 09:00', 'ends_at' => '', 'reason' => ''])->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at', 'ends_at', 'reason']);
        $this->postJson($this->url, $this->input('2040-04-01T09:00', '2040-04-01T10:00', "\u{00A0}\u{200B} "))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($this->url, $this->input('2040-04-01T09:00', '2040-04-01T10:00', str_repeat('x', 501)))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post($this->url, $this->input('2040-04-01T09:00', '2040-04-01T10:00', "  Trimmed \u{00A0}"))->assertSessionHasNoErrors();
        $this->assertTrue(DB::table('branch_closures')->where('reason', 'Trimmed')->exists());

        $this->getJson("{$this->url}/{$id}")->assertOk()->assertJsonPath('reason', 'Edited')->assertJsonPath('phase', 'upcoming')->assertJsonPath('time_zone', 'Asia/Kabul');
        $this->get("/platform/tenants/clinics/51/branches/{$this->branch}/closures/{$id}")->assertNotFound();
        $this->get("/platform/tenants/clinics/50/branches/{$this->other}/closures/{$id}")->assertNotFound();
        $this->put("/platform/tenants/clinics/50/branches/{$this->other}/closures/{$id}", $this->input())->assertNotFound();
        $this->delete("{$this->url}/{$id}")->assertStatus(405);
        $this->assertSame(2, DB::table('branch_closures')->count());
    }

    public function test_access_is_denied_by_default_and_view_cannot_manage(): void
    {
        $this->actingAs($this->owner)->post($this->url, $this->input());
        $id = DB::table('branch_closures')->value('id');
        $other = User::factory()->create();
        $this->actingAs($other)->get($this->url)->assertForbidden();
        $this->actingAs($other)->getJson("{$this->url}/{$id}")->assertForbidden();
        $this->actingAs($other)->post($this->url, $this->input())->assertForbidden();
        $this->actingAs($other)->put("{$this->url}/{$id}", $this->input())->assertForbidden();
        auth()->logout();
        $this->get($this->url)->assertRedirect();
    }

    public function test_listing_filters_sorts_paginates_and_derives_status(): void
    {
        $this->insert(['starts_at' => '2020-12-01 00:00:00', 'ends_at' => '2020-12-02 00:00:00', 'reason' => 'Old flood']);
        $this->insert(['starts_at' => '2040-01-10 07:00:00', 'ends_at' => '2040-01-10 09:00:00', 'reason' => 'Plumbing 100%']);
        $this->insert(['starts_at' => '2040-01-20 00:00:00', 'ends_at' => '2040-01-21 00:00:00', 'reason' => 'Training']);
        $this->insert(['branch_id' => $this->other, 'reason' => 'Other branch']);
        $this->actingAs($this->owner);

        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/branches/closures/index')
            ->where('closures.total', 3)->where('closures.data.0.reason', 'Training')->where('closures.data.2.reason', 'Old flood')
            ->where('closures.data.1.phase', 'active')->where('closures.data.0.phase', 'upcoming')->where('closures.data.2.phase', 'completed')
            ->where('closures.data.0.starts_at', '2040-01-20T04:30')->where('filters.per_page', 20)->where('canManage', true));
        foreach (['upcoming' => 'Training', 'active' => 'Plumbing 100%', 'completed' => 'Old flood'] as $phase => $reason) {
            $this->get("{$this->url}?phase={$phase}")->assertInertia(fn (Assert $page) => $page->where('closures.total', 1)->where('closures.data.0.reason', $reason));
        }
        $this->get("{$this->url}?q=100%25")->assertInertia(fn (Assert $page) => $page->where('closures.total', 1));
        $this->get("{$this->url}?q=%25")->assertInertia(fn (Assert $page) => $page->where('closures.total', 1));
        $this->get("{$this->url}?sort=reason&dir=asc")->assertInertia(fn (Assert $page) => $page->where('closures.data.0.reason', 'Old flood')->where('closures.data.2.reason', 'Training'));
        $this->get("{$this->url}?sort=id;drop&dir=sideways&per_page=7")->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'starts_at')->where('filters.dir', 'desc')->where('filters.per_page', 20));
        $this->get("{$this->url}?starts_from=2040-01-15&starts_to=2040-01-20")->assertInertia(fn (Assert $page) => $page->where('closures.total', 1)->where('closures.data.0.reason', 'Training'));
        $this->get("{$this->url}?ends_to=2020-12-02")->assertInertia(fn (Assert $page) => $page->where('closures.total', 1)->where('closures.data.0.reason', 'Old flood'));
        $this->get("{$this->url}?starts_from=2040-02-31")->assertInertia(fn (Assert $page) => $page->where('filters.starts_from', '')->where('closures.total', 3));
        $this->get("{$this->url}?per_page=10")->assertInertia(fn (Assert $page) => $page->where('closures.per_page', 10));
        foreach (range(1, 40) as $i) {
            $day = Carbon::parse('2041-01-01', 'UTC')->addDays($i);
            $this->insert(['starts_at' => $day->toDateTimeString(), 'ends_at' => $day->addHours(12)->toDateTimeString(), 'reason' => "Bulk {$i}"]);
        }
        $this->get("{$this->url}?q=Bulk&page=2")->assertInertia(fn (Assert $page) => $page->where('closures.current_page', 2)->where('closures.total', 40)->has('closures.data', 20));
    }
}

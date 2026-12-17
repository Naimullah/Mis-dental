<?php

namespace Tests\Feature;

use App\Enums\Weekday;
use App\Models\Clinics\Clinic;
use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Services\Clinics\BranchWorkingHoursService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** T02.05 branch_working_hours: database rules, replace service and HTTP access. */
class BranchWorkingHoursTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $branch;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main']);
        $this->url = "/platform/tenants/clinics/50/branches/{$this->branch}/working-hours";
    }

    private function row(array $override = []): array
    {
        return array_merge([
            'clinic_id' => 50, 'branch_id' => $this->branch, 'weekday' => 0, 'shift_no' => 1,
            'opens_at' => '08:00', 'closes_at' => '12:00', 'created_at' => now(),
        ], $override);
    }

    private function replace(array $shifts): void
    {
        app(BranchWorkingHoursService::class)->replace(
            $this->owner, Clinic::findOrFail(50), ClinicBranch::findOrFail($this->branch), $shifts,
        );
    }

    public function test_the_database_rejects_invalid_rows(): void
    {
        foreach ([
            ['weekday' => 7], ['weekday' => -1], ['shift_no' => 0], ['shift_no' => 5],
            ['opens_at' => '8:00'], ['opens_at' => '25:00'], ['closes_at' => '12:60'],
            ['opens_at' => '12:00', 'closes_at' => '12:00'], ['opens_at' => '13:00', 'closes_at' => '12:00'],
        ] as $bad) {
            try {
                DB::table('branch_working_hours')->insert($this->row($bad));
                $this->fail('Accepted '.json_encode($bad));
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, DB::table('branch_working_hours')->count());
    }

    public function test_the_database_rejects_overlap_touching_and_duplicate_shifts(): void
    {
        DB::table('branch_working_hours')->insert($this->row());
        foreach ([
            ['shift_no' => 2, 'opens_at' => '11:00', 'closes_at' => '14:00'],
            ['shift_no' => 2, 'opens_at' => '12:00', 'closes_at' => '14:00'],
            ['shift_no' => 2, 'opens_at' => '06:00', 'closes_at' => '08:00'],
            ['shift_no' => 1, 'opens_at' => '14:00', 'closes_at' => '16:00'],
        ] as $bad) {
            try {
                DB::table('branch_working_hours')->insert($this->row($bad));
                $this->fail('Accepted '.json_encode($bad));
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
        DB::table('branch_working_hours')->insert($this->row(['shift_no' => 2, 'opens_at' => '13:00', 'closes_at' => '17:00']));
        DB::table('branch_working_hours')->insert($this->row(['weekday' => 1, 'opens_at' => '11:00', 'closes_at' => '14:00']));
        $this->assertSame(3, DB::table('branch_working_hours')->count());
    }

    public function test_identity_is_immutable_and_the_branch_must_belong_to_the_clinic(): void
    {
        $id = DB::table('branch_working_hours')->insertGetId($this->row());
        foreach (['clinic_id' => 51, 'branch_id' => 999, 'created_at' => '2001-01-01 00:00:00'] as $column => $value) {
            try {
                DB::table('branch_working_hours')->where('id', $id)->update([$column => $value]);
                $this->fail("Changed {$column}");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
        $this->expectException(QueryException::class);
        DB::table('branch_working_hours')->insert($this->row(['clinic_id' => 51, 'weekday' => 2]));
    }

    public function test_replace_numbers_shifts_and_an_unchanged_save_writes_and_audits_nothing(): void
    {
        $this->replace([
            ['weekday' => 0, 'opens_at' => '14:00', 'closes_at' => '18:00'],
            ['weekday' => 0, 'opens_at' => '08:00', 'closes_at' => '12:00'],
            ['weekday' => 6, 'opens_at' => '09:00', 'closes_at' => '13:00'],
        ]);
        $rows = DB::table('branch_working_hours')->orderBy('weekday')->orderBy('shift_no')->get();
        $this->assertSame([[0, 1, '08:00'], [0, 2, '14:00'], [6, 1, '09:00']], $rows->map(fn ($r) => [$r->weekday, $r->shift_no, $r->opens_at])->all());
        $this->assertSame(1, DB::table('audit_logs')->where(['action' => 'branch.working_hours_updated', 'clinic_id' => 50])->count());

        $this->replace([
            ['weekday' => 6, 'opens_at' => '09:00', 'closes_at' => '13:00'],
            ['weekday' => 0, 'opens_at' => '08:00', 'closes_at' => '12:00'],
            ['weekday' => 0, 'opens_at' => '14:00', 'closes_at' => '18:00'],
        ]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'branch.working_hours_updated')->count());

        $this->replace([]);
        $this->assertSame(0, DB::table('branch_working_hours')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'branch.working_hours_updated')->count());
    }

    public function test_invalid_schedules_are_refused_and_change_nothing(): void
    {
        $this->replace([['weekday' => 1, 'opens_at' => '08:00', 'closes_at' => '12:00']]);
        $bad = [
            'five shifts' => array_map(fn ($i) => ['weekday' => 2, 'opens_at' => sprintf('%02d:00', 6 + $i * 2), 'closes_at' => sprintf('%02d:30', 6 + $i * 2)], range(0, 4)),
            'overnight' => [['weekday' => 2, 'opens_at' => '20:00', 'closes_at' => '02:00']],
            'overlap' => [['weekday' => 2, 'opens_at' => '08:00', 'closes_at' => '12:00'], ['weekday' => 2, 'opens_at' => '11:00', 'closes_at' => '15:00']],
            'touching' => [['weekday' => 2, 'opens_at' => '08:00', 'closes_at' => '12:00'], ['weekday' => 2, 'opens_at' => '12:00', 'closes_at' => '15:00']],
        ];
        foreach ($bad as $name => $shifts) {
            try {
                $this->replace($shifts);
                $this->fail("Accepted {$name}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('shifts', $e->errors(), $name);
            }
        }
        $this->assertSame(1, DB::table('branch_working_hours')->count());
        $this->assertSame(1, DB::table('branch_working_hours')->where('weekday', 1)->count());
    }

    public function test_a_closed_clinic_or_branch_is_frozen(): void
    {
        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second']);
        DB::table('clinic_branches')->where('id', $second)->update(['status' => 'closed']);
        try {
            app(BranchWorkingHoursService::class)->replace($this->owner, Clinic::findOrFail(50), ClinicBranch::findOrFail($second), [['weekday' => 0, 'opens_at' => '08:00', 'closes_at' => '12:00']]);
            $this->fail('Changed a closed branch');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        try {
            $this->replace([['weekday' => 0, 'opens_at' => '08:00', 'closes_at' => '12:00']]);
            $this->fail('Changed a closed clinic');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame(0, DB::table('branch_working_hours')->count());
    }

    public function test_http_view_save_scope_and_missing_delete_route(): void
    {
        $this->actingAs($this->owner);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/branches/working-hours/index')
            ->where('canManage', true)->where('maxShifts', 4)->has('weekdays', 7)->where('shifts', []));
        $this->put($this->url, ['shifts' => [['weekday' => 3, 'opens_at' => '09:00', 'closes_at' => '17:00']]])->assertSessionHasNoErrors();
        $this->putJson($this->url, ['shifts' => [['weekday' => 3, 'opens_at' => '9:00', 'closes_at' => '17:00']]])
            ->assertUnprocessable()->assertJsonValidationErrors('shifts.0.opens_at');
        $this->putJson($this->url, ['shifts' => [], 'clinic_id' => 51])->assertUnprocessable();
        $this->putJson($this->url, [])->assertUnprocessable();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('shifts.0.weekday', 3)->where('shifts.0.shift_no', 1));
        $this->get("/platform/tenants/clinics/51/branches/{$this->branch}/working-hours")->assertNotFound();
        $this->delete($this->url)->assertStatus(405);
    }

    public function test_unprivileged_users_are_refused_and_a_closed_branch_cannot_be_managed(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other)->get($this->url)->assertForbidden();
        $this->actingAs($other)->put($this->url, ['shifts' => []])->assertForbidden();

        DB::table('clinic_branches')->where('id', $this->branch)->update(['status' => 'closed']);
        $this->actingAs($this->owner)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    }

    public function test_weekday_helpers(): void
    {
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], array_map(fn (Weekday $d) => $d->isoNumber(), Weekday::cases()));
        $this->assertSame(Weekday::Monday, Weekday::displayOrder('en')[0]);
        $this->assertSame(Weekday::Saturday, Weekday::displayOrder('fa-AF')[0]);
        $this->assertSame(Weekday::Saturday, Weekday::displayOrder('ps-AF')[0]);
        $this->assertCount(7, Weekday::displayOrder('fa-AF'));
    }
}

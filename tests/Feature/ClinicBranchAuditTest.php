<?php

namespace Tests\Feature;

use App\Enums\BranchStatus;
use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\ClinicSetting;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\BranchService;
use App\Services\Clinics\ClinicService;
use App\Services\Clinics\MainBranchRemediation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Table 29: audit values and branch id, state changes, time zone and country checks, isolation, main branch. */
class ClinicBranchAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $entity50;

    private int $entity51;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('locales')->insertOrIgnore([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'XX', 'iso3' => 'XXX', 'english_name' => 'Retired land', 'is_active' => false],
        ]);
        DB::table('currencies')->insert([['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => '؋', 'minor_units' => 2, 'is_active' => true]]);
        foreach ([50, 51] as $clinic) {
            ClinicSetting::factory()->forClinic($clinic)->create();
        }
        $this->entity50 = $this->entity(50);
        $this->entity51 = $this->entity(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
    }

    public function test_every_branch_event_records_before_and_after_values_and_its_branch(): void
    {
        $branch = $this->service()->create($this->owner, 50, $this->input(['code' => 'north', 'name' => 'North wing', 'opened_on' => '2026-03-01']));
        $this->assertEquals([
            'code' => [null, 'NORTH'], 'name' => [null, 'North wing'], 'country_iso2' => [null, 'AF'], 'time_zone' => [null, 'Asia/Kabul'],
            'currency_code' => [null, 'AFN'], 'default_locale_code' => [null, 'en'], 'opened_on' => [null, '2026-03-01'],
            'legal_entity_id' => [null, (string) $this->entity50], 'status' => [null, 'draft'], 'is_main_branch' => [null, 'false'],
        ], $this->changes('created', $branch->id));

        $this->service()->update($this->owner, 50, $branch->id, $this->details(['name' => 'North wing 2', 'time_zone' => 'Asia/Dubai', 'opened_on' => null]));
        $this->assertEquals([
            'name' => ['North wing', 'North wing 2'], 'time_zone' => ['Asia/Kabul', 'Asia/Dubai'], 'opened_on' => ['2026-03-01', null],
        ], $this->changes('updated', $branch->id));
        $this->service()->update($this->owner, 50, $branch->id, $this->details(['name' => 'North wing 2', 'time_zone' => 'Asia/Dubai', 'opened_on' => null]));
        $this->assertSame(1, $this->events('updated', $branch->id)->count(), 'Saving the same details writes nothing.');

        foreach (['active' => 'activated', 'suspended' => 'suspended', 'closed' => 'closed'] as $status => $event) {
            $from = $branch->fresh()->status->value;
            $this->service()->changeStatus($this->owner, 50, $branch->id, $status);
            $this->assertEquals(['status' => [$from, $status]], $this->changes($event, $branch->id), $event);
        }

        $audit = app(AuditTrail::class);
        foreach (AuditLog::query()->where('entity_type', 'clinic_branch')->get() as $event) {
            $this->assertSame([50, $branch->id], [(int) $event->clinic_id, (int) $event->branch_id], $event->action);
            $this->assertTrue($audit->verify($event), $event->action);
        }
        foreach (DB::table('audit_log_changes')->get() as $row) {
            $this->assertTrue($audit->verifyChange([
                'audit_log_id' => $row->audit_log_id, 'field' => $row->field, 'old_value' => $row->old_value,
                'new_value' => $row->new_value, 'integrity_hash' => $row->integrity_hash,
            ]));
        }
    }

    public function test_a_main_branch_change_records_both_branches_and_leaves_exactly_one_main(): void
    {
        $first = $this->activeBranch('FIRST');
        $second = $this->activeBranch('SECOND');

        $this->service()->makeMain($this->owner, 50, $first->id);
        $this->assertEquals([
            'is_main_branch' => ['false', 'true'], 'main_branch' => [null, (string) $first->id],
        ], $this->changes('main_changed', $first->id));

        $this->service()->makeMain($this->owner, 50, $second->id);
        $this->assertEquals([
            'is_main_branch' => ['false', 'true'], 'main_branch' => [(string) $first->id, (string) $second->id],
        ], $this->changes('main_changed', $second->id));
        $this->assertSame([$second->id], ClinicBranch::query()->where('clinic_id', 50)->where('is_main_branch', true)->pluck('id')->all());

        $this->service()->makeMain($this->owner, 50, $second->id);
        $this->assertSame(1, $this->events('main_changed', $second->id)->count(), 'Making the main branch main again writes nothing.');
    }

    public function test_a_new_clinic_and_the_backfill_record_the_main_branch_with_its_branch(): void
    {
        $clinic = app(ClinicService::class)->create($this->owner, [
            'code' => 'HRT-SMILE', 'name' => 'Herat Dental', 'facility_type' => 'dental_clinic',
            'ownership_type' => 'private', 'default_locale_code' => 'en',
        ]);
        $main = ClinicBranch::query()->where('clinic_id', $clinic->id)->sole();

        $this->assertSame(1, ClinicBranch::query()->where('clinic_id', $clinic->id)->where('is_main_branch', true)->count());
        $this->assertEquals([
            'code' => [null, 'MAIN'], 'name' => [null, 'Herat Dental'], 'status' => [null, 'draft'], 'is_main_branch' => [null, 'true'],
        ], $this->changes('created', $main->id));
        $event = $this->events('created', $main->id)->sole();
        $this->assertSame([$clinic->id, $main->id], [(int) $event->clinic_id, (int) $event->branch_id]);

        // A clinic with no branch at all (written before main branches were automatic) is backfilled by the console command.
        $bare = DB::table('clinics')->insertGetId([
            'code' => 'OLD-1', 'name' => 'Old clinic', 'facility_type' => 'dental_clinic', 'ownership_type' => 'private',
            'status' => 'draft', 'default_locale_code' => 'en', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(1, app(MainBranchRemediation::class)->apply($this->owner, [$bare]));
        $backfilled = ClinicBranch::query()->where('clinic_id', $bare)->sole();
        $event = $this->events('created', $backfilled->id)->sole();
        $this->assertSame(['console', $bare, $backfilled->id], [$event->source, (int) $event->clinic_id, (int) $event->branch_id]);
    }

    public function test_a_failed_audit_detail_undoes_the_branch_write(): void
    {
        DB::unprepared("CREATE TRIGGER fixture_refuse_branch_detail BEFORE INSERT ON audit_log_changes WHEN NEW.field = 'name' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->postJson('/platform/tenants/clinics/50/branches', $this->input())->assertServerError();
        } finally {
            DB::unprepared('DROP TRIGGER fixture_refuse_branch_detail');
        }

        $this->assertSame(0, ClinicBranch::query()->where('clinic_id', 50)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'branch.created')->count());
    }

    public function test_invalid_state_changes_are_refused_and_change_nothing(): void
    {
        $draft = $this->service()->create($this->owner, 50, $this->input(['code' => 'DRAFTY']));
        $active = $this->activeBranch('ACTIVE');

        foreach ([[$draft, 'suspended'], [$active, 'draft'], [$draft, 'unknown'], [$draft, ['active']]] as [$branch, $status]) {
            $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, 50, $branch->id, $status), 'status');
        }

        $this->service()->changeStatus($this->owner, 50, $active->id, 'closed');
        foreach (['active', 'suspended', 'draft'] as $status) {
            $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, 50, $active->id, $status), 'status');
        }
        $this->assertInvalid(fn () => $this->service()->update($this->owner, 50, $active->id, $this->details()), 'status');
        $this->assertSame(['closed', 'draft'], [$active->fresh()->status->value, $draft->fresh()->status->value]);
    }

    public function test_time_zone_country_and_entity_checks(): void
    {
        foreach (['Mars/Phobos', 'UTC+3', 'Kabul', 'asia/kabul '] as $zone) {
            $this->assertInvalid(fn () => $this->service()->create($this->owner, 50, $this->input(['code' => 'TZ', 'time_zone' => $zone])), 'time_zone');
        }
        foreach (['Asia/Kabul', 'UTC', 'America/New_York'] as $i => $zone) {
            $this->assertSame($zone, $this->service()->create($this->owner, 50, $this->input(['code' => "TZ{$i}", 'time_zone' => $zone]))->time_zone);
        }
        $this->assertInvalid(fn () => $this->service()->create($this->owner, 50, $this->input(['code' => 'OLD', 'country_iso2' => 'XX'])), 'country_iso2');
        $this->assertInvalid(fn () => $this->service()->create($this->owner, 50, $this->input(['code' => 'CUR', 'currency_code' => 'ZZZ'])), 'currency_code');
        $this->assertInvalid(fn () => $this->service()->create($this->owner, 50, $this->input(['code' => 'LOC', 'default_locale_code' => 'xx'])), 'default_locale_code');
        $this->assertSame(3, ClinicBranch::query()->where('clinic_id', 50)->count());
    }

    public function test_a_branch_cannot_link_to_another_clinics_legal_entity(): void
    {
        $this->assertInvalid(fn () => $this->service()->create($this->owner, 50, $this->input(['code' => 'LINK', 'legal_entity_id' => $this->entity51])), 'legal_entity_id');

        $branch = $this->service()->create($this->owner, 50, $this->input(['code' => 'OWN']));
        $this->assertInvalid(fn () => $this->service()->update($this->owner, 50, $branch->id, $this->details(['legal_entity_id' => $this->entity51])), 'legal_entity_id');
        $this->assertSame($this->entity50, $branch->fresh()->legal_entity_id);
        $this->assertSame(0, DB::table('clinic_branches')->where('legal_entity_id', $this->entity51)->count());
    }

    public function test_one_clinic_never_reads_or_changes_another_clinics_branches(): void
    {
        $mine = $this->activeBranch('MINE');
        $theirs = $this->service()->create($this->owner, 51, $this->input(['code' => 'THEIRS', 'legal_entity_id' => $this->entity51]));
        $url = '/platform/tenants/clinics/50/branches';

        $this->putJson("{$url}/{$theirs->id}", $this->details(['name' => 'Taken']))->assertNotFound();
        $this->patchJson("{$url}/{$theirs->id}/status", ['status' => 'active'])->assertNotFound();
        $this->patchJson("{$url}/{$theirs->id}/main")->assertNotFound();
        $this->assertSame(['THEIRS', 'draft', false], [$theirs->fresh()->code, $theirs->fresh()->status->value, $theirs->fresh()->is_main_branch]);
        $this->assertNotSame('Taken', $theirs->fresh()->name);

        $rows = $this->get($url)->assertOk()->viewData('page')['props']['branches']['data'];
        $this->assertSame(['MINE'], array_column($rows, 'code'));
        $this->assertSame(0, DB::table('audit_logs')->where('clinic_id', 51)->where('action', 'like', 'branch.%')->where('entity_id', '<>', (string) $theirs->id)->count());
        $this->assertSame($mine->id, ClinicBranch::query()->where('clinic_id', 50)->sole()->id);
    }

    public function test_clinic_scope_and_unprivileged_users_cannot_change_branches(): void
    {
        $branch = $this->activeBranch('MINE');
        $url = '/platform/tenants/clinics/50/branches';

        foreach ([User::factory()->create(['scope' => 'clinic']), User::factory()->create(['scope' => 'platform'])] as $outsider) {
            $this->actingAs($outsider);
            $this->getJson($url)->assertForbidden();
            $this->postJson($url, $this->input(['code' => 'NOPE']))->assertForbidden();
            $this->putJson("{$url}/{$branch->id}", $this->details(['name' => 'Changed']))->assertForbidden();
            $this->patchJson("{$url}/{$branch->id}/status", ['status' => 'suspended'])->assertForbidden();
            $this->patchJson("{$url}/{$branch->id}/main")->assertForbidden();
        }
        $this->assertSame(['MINE', 'active'], [$branch->fresh()->code, $branch->fresh()->status->value]);
        $this->assertSame(1, ClinicBranch::query()->where('clinic_id', 50)->count());
    }

    public function test_the_main_branch_of_a_draft_clinic_can_still_be_closed_but_an_active_clinic_is_protected(): void
    {
        // Documented behaviour: "at least one main branch" is kept by creation, not by refusing a close in a draft clinic.
        $branch = $this->activeBranch('MAIN');
        $this->service()->makeMain($this->owner, 50, $branch->id);
        $this->service()->changeStatus($this->owner, 50, $branch->id, 'closed');
        $this->assertSame(1, ClinicBranch::query()->where('clinic_id', 50)->where('is_main_branch', true)->count());

        $other = $this->activeBranch('OTHER');
        $this->service()->makeMain($this->owner, 50, $other->id);
        DB::table('clinics')->where('id', 50)->update(['status' => 'active']);
        $this->assertInvalid(fn () => $this->service()->changeStatus($this->owner, 50, $other->id, 'suspended'), 'status');
        $this->assertSame('active', $other->fresh()->status->value);
    }

    public function test_a_draft_branch_is_called_planned_in_every_language_and_stays_draft_in_the_data(): void
    {
        $labels = [];
        foreach (['en', 'fa-AF', 'ps-AF'] as $locale) {
            app()->setLocale($locale);
            $labels[$locale] = BranchStatus::Draft->label();
        }
        app()->setLocale('en');

        $this->assertSame(['en' => 'Planned', 'fa-AF' => 'برنامه‌ریزی‌شده', 'ps-AF' => 'پلان شوی'], $labels);
        $branch = $this->service()->create($this->owner, 50, $this->input(['code' => 'SOON']));
        $props = $this->get('/platform/tenants/clinics/50/branches')->assertOk()->viewData('page')['props'];

        $this->assertSame('draft', $branch->fresh()->getRawOriginal('status'));
        $this->assertSame('Planned', collect($props['statusOptions'])->firstWhere('value', 'draft')['label']);
        $this->assertSame('draft', $props['branches']['data'][0]['status']);
    }

    private function service(): BranchService
    {
        return app(BranchService::class);
    }

    private function activeBranch(string $code): ClinicBranch
    {
        $branch = $this->service()->create($this->owner, 50, $this->input(['code' => $code]));
        $this->service()->changeStatus($this->owner, 50, $branch->id, 'active');

        return $branch->fresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function details(array $overrides = []): array
    {
        return [
            'name' => 'Main branch', 'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul', 'currency_code' => 'AFN',
            'default_locale_code' => 'en', 'legal_entity_id' => $this->entity50, ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return ['code' => 'MAIN', ...$this->details(), ...$overrides];
    }

    private function entity(int $clinicId): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinicId, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinicId,
            'registration_status' => 'registered', 'registration_number' => '001', 'registered_at' => '2020-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return Collection<int, \stdClass> */
    private function events(string $action, int $branchId): Collection
    {
        return DB::table('audit_logs')->where('action', 'branch.'.$action)->where('entity_type', 'clinic_branch')
            ->where('entity_id', (string) $branchId)->orderBy('occurred_at')->orderBy('id')->get();
    }

    /** @return array<string, array{0: string|null, 1: string|null}> */
    private function changes(string $action, int $branchId, int $index = 0): array
    {
        $event = $this->events($action, $branchId)[$index];

        return DB::table('audit_log_changes')->where('audit_log_id', $event->id)->get()
            ->mapWithKeys(fn ($row) => [$row->field => [$row->old_value, $row->new_value]])->all();
    }

    private function assertInvalid(callable $write, string $field): void
    {
        try {
            $write();
            $this->fail("Expected a validation error on {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }
}

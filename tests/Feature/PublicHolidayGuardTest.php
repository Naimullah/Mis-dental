<?php

namespace Tests\Feature;

use App\Enums\PublicHolidayStatus;
use App\Models\Audit\AuditLog;
use App\Models\PublicHolidays\PublicHoliday;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Reference\PublicHolidaySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** Table 093: states, database guards, uniqueness, factory and the audited seeder. */
class PublicHolidayGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'migrations/reference-data/2026_12_22_230000_add_public_holiday_states_and_guards.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
        ]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $override = []): array
    {
        return $override + ['country_code' => 'AF', 'administrative_area_id' => null, 'holiday_date' => '2027-03-21', 'name' => 'Nowruz', 'status' => 'draft'];
    }

    /** @param array<string, mixed> $override */
    private function add(array $override = []): int
    {
        return DB::table('public_holidays')->insertGetId($this->row($override));
    }

    private function refuse(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected the database to refuse the write.');
        } catch (QueryException $error) {
            $this->assertContains((string) $error->getCode(), ['23000', 'HY000']);
        }
    }

    /** @param array<string, mixed> $values */
    private function update(int $id, array $values): void
    {
        DB::table('public_holidays')->where('id', $id)->update($values);
    }

    private function stateOf(int $id): string
    {
        return DB::table('public_holidays')->where('id', $id)->value('status');
    }

    public function test_enum_allows_only_the_named_moves(): void
    {
        $allowed = [];
        foreach (PublicHolidayStatus::cases() as $from) {
            foreach (PublicHolidayStatus::cases() as $to) {
                if ($from->canMoveTo($to)) {
                    $allowed[] = $from->value.'>'.$to->value.'='.$from->actionTo($to);
                } else {
                    $this->assertNull($from->actionTo($to));
                }
            }
        }

        $this->assertSame(['draft>confirmed=confirm', 'draft>cancelled=cancel', 'confirmed>cancelled=cancel', 'cancelled>draft=reopen'], $allowed);
        $this->assertSame(PublicHoliday::STATUSES, PublicHolidayStatus::values());
    }

    public function test_status_name_date_and_country_are_bounded(): void
    {
        foreach (['active', 'inactive', '', 'DRAFT', null] as $bad) {
            $this->refuse(fn () => $this->add(['status' => $bad]));
        }
        foreach (['', '   ', str_repeat('a', 181), "A\tB", "A\nB", "A\x00B", null] as $bad) {
            $this->refuse(fn () => $this->add(['name' => $bad]));
        }
        foreach (['2027-02-30', '2027-13-01', '2027-1-1', 'not a date', '1899-12-31', '2201-01-01', '2027-03-21 00:00:00', null] as $bad) {
            $this->refuse(fn () => $this->add(['holiday_date' => $bad]));
        }
        foreach (['af', 'XX', 'AFG', null] as $bad) {
            $this->refuse(fn () => $this->add(['country_code' => $bad]));
        }

        $this->add(['name' => str_repeat('ت', 180), 'holiday_date' => '1900-01-01']);
        $this->add(['holiday_date' => '2200-12-31']);
        $this->assertSame(2, DB::table('public_holidays')->count());

        $id = $this->add(['name' => 'Edit me']);
        $this->refuse(fn () => $this->update($id, ['name' => '']));
        $this->refuse(fn () => $this->update($id, ['holiday_date' => '2027-02-30']));
        $this->refuse(fn () => $this->update($id, ['status' => 'active']));
    }

    public function test_country_is_fixed_and_rows_are_never_deleted(): void
    {
        $id = $this->add();

        $this->refuse(fn () => $this->update($id, ['country_code' => 'PK']));
        $this->refuse(fn () => $this->update($id, ['id' => 999]));
        $this->refuse(fn () => DB::table('public_holidays')->where('id', $id)->delete());
        $this->assertSame(1, DB::table('public_holidays')->count());
    }

    public function test_only_the_named_state_moves_reach_the_table_and_a_move_changes_nothing_else(): void
    {
        $draft = $this->add();
        $this->refuse(fn () => $this->update($draft, ['status' => 'confirmed', 'name' => 'Renamed']));
        $this->update($draft, ['status' => 'confirmed']);
        $this->refuse(fn () => $this->update($draft, ['status' => 'draft']));
        $this->update($draft, ['name' => 'Corrected while confirmed', 'holiday_date' => '2027-03-22']);
        $this->update($draft, ['status' => 'cancelled']);
        $this->refuse(fn () => $this->update($draft, ['status' => 'confirmed']));
        $this->refuse(fn () => $this->update($draft, ['name' => 'Frozen']));
        $this->refuse(fn () => $this->update($draft, ['holiday_date' => '2027-03-23']));
        $this->update($draft, ['status' => 'draft']);
        $this->assertSame('draft', $this->stateOf($draft));
        $this->update($draft, ['status' => 'cancelled']);
        $this->assertSame('cancelled', $this->stateOf($draft));
    }

    public function test_one_live_holiday_per_country_area_date_and_name(): void
    {
        $area = DB::table('administrative_areas')->insertGetId(['country_code' => 'AF', 'area_code' => 'KAB', 'canonical_name' => 'Kabul', 'level_code' => 'province', 'is_active' => true]);
        $first = $this->add();

        $this->refuse(fn () => $this->add(['name' => '  NOWRUZ ']));
        $this->refuse(fn () => $this->add(['status' => 'confirmed']));
        $this->add(['administrative_area_id' => $area]);
        $this->refuse(fn () => $this->add(['administrative_area_id' => $area]));
        $this->add(['name' => 'Another holiday on the same date']);
        $this->add(['country_code' => 'PK']);
        $this->add(['holiday_date' => '2028-03-21']);

        $this->update($first, ['status' => 'cancelled']);
        $second = $this->add();
        $this->refuse(fn () => $this->update($first, ['status' => 'draft']));
        $this->assertSame('cancelled', $this->stateOf($first));
        $this->update($second, ['status' => 'cancelled']);
        $this->update($first, ['status' => 'draft']);
    }

    public function test_replay_converts_old_states_and_stops_on_duplicates_without_changing_anything(): void
    {
        $migration = require database_path(self::PATH);
        $migration->down();

        $this->add(['status' => 'active']);
        $this->add(['status' => 'inactive', 'name' => 'Old']);
        $duplicate = $this->add(['status' => 'active', 'name' => ' nowruz ']);

        try {
            $migration->up();
            $this->fail('Duplicates must stop the migration.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('duplicate', $error->getMessage());
        }
        $this->assertSame(['active', 'inactive', 'active'], DB::table('public_holidays')->orderBy('id')->pluck('status')->all());

        DB::table('public_holidays')->where('id', $duplicate)->delete();
        $migration->up();
        $this->assertSame(['draft', 'cancelled'], DB::table('public_holidays')->orderBy('id')->pluck('status')->all());
        $this->refuse(fn () => $this->add(['status' => 'active', 'name' => 'Guards are back']));
    }

    public function test_factory_states_and_model_casts(): void
    {
        $holiday = PublicHoliday::factory()->create();
        $this->assertSame(PublicHolidayStatus::Draft, $holiday->refresh()->status);
        $this->assertNull($holiday->administrative_area_id);
        $this->assertSame(PublicHolidayStatus::Confirmed, PublicHoliday::factory()->confirmed()->create()->status);
        $this->assertSame(PublicHolidayStatus::Cancelled, PublicHoliday::factory()->cancelled()->forCountry('PK')->create()->status);
        $this->assertSame('PK', PublicHoliday::query()->where('status', 'cancelled')->value('country_code'));
    }

    public function test_seeder_adds_audited_drafts_once_and_preserves_edits(): void
    {
        $this->seed(PublicHolidaySeeder::class);
        $this->assertSame([['Nowruz', 'draft'], ['Independence Day', 'draft']], DB::table('public_holidays')->orderBy('id')->get(['name', 'status'])->map(fn ($row) => [$row->name, $row->status])->all());

        $logs = AuditLog::where('entity_type', 'public_holiday')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertSame('public_holiday.created', $log->action);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertStringNotContainsString('Nowruz', (string) json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]));

        $first = (int) DB::table('public_holidays')->min('id');
        $this->update($first, ['status' => 'confirmed']);
        $this->seed(PublicHolidaySeeder::class);
        $this->assertSame(2, DB::table('public_holidays')->count());
        $this->assertSame('confirmed', $this->stateOf($first));
        $this->assertCount(2, AuditLog::where('entity_type', 'public_holiday')->get());
    }

    public function test_seeder_rolls_back_on_failed_audit_and_does_nothing_outside_local_and_testing(): void
    {
        DB::unprepared("CREATE TRIGGER fail_holiday_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'public_holiday.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->seed(PublicHolidaySeeder::class);
            $this->fail('Expected audit failure.');
        } catch (\Throwable $error) {
            $this->assertStringContainsString('audit', strtolower($error->getMessage()));
        }
        $this->assertSame(0, DB::table('public_holidays')->count());
        DB::unprepared('DROP TRIGGER fail_holiday_audit');

        $this->app->detectEnvironment(fn () => 'production');
        app(PublicHolidaySeeder::class)->setContainer($this->app)->__invoke();
        $this->assertDatabaseCount('public_holidays', 0);
    }
}

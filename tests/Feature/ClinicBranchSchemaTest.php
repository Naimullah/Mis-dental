<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Table 29: the branch factory, and the identity and lifecycle guard the database keeps on its own. */
class ClinicBranchSchemaTest extends TestCase
{
    use RefreshDatabase;

    private int $entity50;

    private int $entity51;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('locales')->insertOrIgnore([['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]]);
        DB::table('countries')->insertOrIgnore([['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]]);
        DB::table('currencies')->insertOrIgnore([['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => '؋', 'minor_units' => 2, 'is_active' => true]]);
        $this->entity50 = $this->entity(50);
        $this->entity51 = $this->entity(51);
    }

    public function test_factory_makes_draft_active_suspended_closed_and_main_rows(): void
    {
        $draft = ClinicBranch::factory()->forClinic(50)->create();
        $active = ClinicBranch::factory()->forClinic(50)->active()->withLegalEntity($this->entity50)->create();
        $suspended = ClinicBranch::factory()->forClinic(50)->suspended()->create();
        $closed = ClinicBranch::factory()->forClinic(51)->closed()->main()->create();

        $this->assertSame(['draft', 'active', 'suspended', 'closed'], [
            $draft->fresh()->status->value, $active->fresh()->status->value,
            $suspended->fresh()->status->value, $closed->fresh()->status->value,
        ]);
        $this->assertTrue($closed->fresh()->is_main_branch);
        $this->assertFalse($draft->fresh()->is_main_branch);
        $this->assertSame(50, $active->clinic->id);
        $this->assertSame($this->entity50, $active->legalEntity->id);
        $this->assertSame(4, ClinicBranch::query()->count());
    }

    public function test_the_database_refuses_an_active_branch_without_a_registered_entity_of_its_own_clinic(): void
    {
        $this->refuses(fn () => ClinicBranch::factory()->forClinic(50)->active()->create());
        $this->refuses(fn () => ClinicBranch::factory()->forClinic(50)->active()->withLegalEntity($this->entity51)->create());
        $this->refuses(fn () => ClinicBranch::factory()->forClinic(50)->withLegalEntity($this->entity51)->create());
        $this->refuses(fn () => ClinicBranch::factory()->forClinic(50)->active()->withLegalEntity($this->entity50)->create(['time_zone' => null]));

        $this->assertSame(0, ClinicBranch::query()->count());
    }

    public function test_code_is_unique_within_a_clinic_and_one_main_branch_per_clinic(): void
    {
        ClinicBranch::factory()->forClinic(50)->main()->create(['code' => 'MAIN']);
        ClinicBranch::factory()->forClinic(51)->main()->create(['code' => 'MAIN']);

        $this->refuses(fn () => ClinicBranch::factory()->forClinic(50)->create(['code' => 'MAIN']));
        $this->refuses(fn () => ClinicBranch::factory()->forClinic(50)->main()->create(['code' => 'SECOND']));
        $this->assertSame(2, ClinicBranch::query()->count());
    }

    public function test_a_branch_keeps_its_id_clinic_and_code(): void
    {
        $branch = ClinicBranch::factory()->forClinic(50)->create(['code' => 'NORTH']);

        foreach ([['clinic_id' => 51], ['code' => 'SOUTH'], ['id' => $branch->id + 100]] as $move) {
            try {
                DB::transaction(fn () => DB::table('clinic_branches')->where('id', $branch->id)->update($move));
                $this->fail('Expected the database to refuse: '.json_encode($move));
            } catch (QueryException $exception) {
                $this->assertStringContainsString('A branch keeps its id, clinic and code', $exception->getMessage());
            }
        }
        DB::table('clinic_branches')->where('id', $branch->id)->update(['name' => 'Renamed', 'is_main_branch' => true]);

        $this->assertSame(['NORTH', 50, 'Renamed'], [$branch->fresh()->code, $branch->fresh()->clinic_id, $branch->fresh()->name]);
    }

    public function test_status_only_follows_the_lifecycle_and_closed_is_final(): void
    {
        $allowed = [
            'draft' => ['active', 'closed'],
            'active' => ['suspended', 'closed'],
            'suspended' => ['active', 'closed'],
            'closed' => [],
        ];
        $all = array_keys($allowed);

        foreach ($allowed as $from => $targets) {
            foreach ($all as $to) {
                $id = $this->branchIn($from);
                $attempt = fn () => DB::transaction(fn () => DB::table('clinic_branches')->where('id', $id)->update(['status' => $to]));
                if ($from === $to || in_array($to, $targets, true)) {
                    $attempt();
                    $this->assertSame($to, DB::table('clinic_branches')->where('id', $id)->value('status'), "{$from} to {$to}");
                } else {
                    try {
                        $attempt();
                        $this->fail("Accepted {$from} to {$to}");
                    } catch (QueryException $exception) {
                        $this->assertStringContainsString('That branch status change is not allowed', $exception->getMessage());
                        $this->assertSame($from, DB::table('clinic_branches')->where('id', $id)->value('status'), "{$from} to {$to}");
                    }
                }
            }
        }
    }

    public function test_the_tenant_key_and_lookup_indexes_exist(): void
    {
        $indexes = DB::table('sqlite_schema')->where('tbl_name', 'clinic_branches')->where('type', 'index')->pluck('name')->all();
        $triggers = DB::table('sqlite_schema')->where('tbl_name', 'clinic_branches')->where('type', 'trigger')->pluck('name')->all();

        foreach ([
            'clinic_branches_code_unique', 'clinic_branches_tenant_unique', 'clinic_branches_one_main_unique',
            'clinic_branches_status_index', 'clinic_branches_legal_entity_idx', 'clinic_branches_country_idx',
            'clinic_branches_currency_idx', 'clinic_branches_default_locale_idx',
        ] as $index) {
            $this->assertContains($index, $indexes);
        }
        foreach (['clinic_branches_identity', 'clinic_branches_lifecycle', 'clinic_branches_require_entity_insert'] as $trigger) {
            $this->assertContains($trigger, $triggers);
        }
    }

    private function branchIn(string $status): int
    {
        // A fixture row is inserted already in its status, so the lifecycle guard is not walked.
        // Every fixture carries its clinic's registered entity, so a move to active is allowed by the entity rule.
        $branch = ClinicBranch::factory()->forClinic(50)->withLegalEntity($this->entity50);
        $branch = match ($status) {
            'active' => $branch->active(),
            'suspended' => $branch->suspended(),
            'closed' => $branch->closed(),
            default => $branch,
        };

        return $branch->create()->id;
    }

    private function entity(int $clinicId): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinicId, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinicId,
            'registration_status' => 'registered', 'registration_number' => '001', 'registered_at' => '2020-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param Closure(): mixed $write */
    private function refuses(Closure $write): void
    {
        try {
            DB::transaction(fn () => $write());
            $this->fail('Expected the database to refuse the branch.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}

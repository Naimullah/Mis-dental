<?php

namespace Tests\Feature;

use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\DocumentNumberSequences\DocumentNumberSequence;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class DocumentNumberSequenceSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** An active yearly or never-restarting policy of clinic 41 (or another clinic), created inactive and then switched on like the service does. */
    private function policy(int $clinic = 41, string $type = 'invoice', string $reset = 'yearly', bool $active = true): DocumentNumberingPolicy
    {
        $this->ensureClinic($clinic);
        $policy = DocumentNumberingPolicy::factory()->forClinic($clinic)->state([
            'document_type' => $type, 'prefix' => strtoupper(substr($type, 0, 3)), 'include_year' => $reset === 'yearly', 'reset_period' => $reset,
        ])->create();
        if ($active) {
            DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);
        }

        return $policy->fresh();
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function row(DocumentNumberingPolicy $policy, array $over = []): array
    {
        return array_merge(['clinic_id' => $policy->clinic_id, 'numbering_policy_id' => $policy->id, 'period_key' => $policy->reset_period->value === 'yearly' ? '2026' : 'ALL',
            'current_value' => 1, 'updated_at' => now()->utc()->format('Y-m-d H:i:s')], $over);
    }

    private function insert(DocumentNumberingPolicy $policy, array $over = []): int
    {
        return DB::table('document_number_sequences')->insertGetId($this->row($policy, $over));
    }

    private function refuses(callable $do, string $why): void
    {
        try {
            $do();
            $this->fail("Expected refusal: $why");
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_table_has_the_approved_columns_and_indexes_and_runs_on_memory_sqlite(): void
    {
        $this->assertSame(['id', 'clinic_id', 'numbering_policy_id', 'period_key', 'current_value', 'updated_at'], Schema::getColumnListing('document_number_sequences'));
        $indexes = collect(DB::select("PRAGMA index_list('document_number_sequences')"));
        $this->assertContains('document_number_sequences_policy', $indexes->pluck('name')->all());
        $this->assertTrue($indexes->contains(fn ($i) => $i->unique && str_starts_with($i->name, 'sqlite_autoindex')));
        $sequence = DocumentNumberSequence::factory()->forPolicy($this->policy(), '2026')->advancedTo(3)->create();
        $this->assertSame(3, $sequence->current_value);
        $this->assertSame(3, DB::table('document_number_sequences')->value('current_value'));
    }

    public function test_keys_reject_other_clinics_and_missing_records_and_deletes_are_restricted(): void
    {
        $mine = $this->policy(41);
        $theirs = $this->policy(42);
        $this->insert($mine);
        $this->refuses(fn () => $this->insert($theirs, ['clinic_id' => 41]), 'another clinic policy');
        $this->refuses(fn () => $this->insert($mine, ['numbering_policy_id' => 9999]), 'missing policy');
        $this->refuses(fn () => $this->insert($mine, ['clinic_id' => 9999]), 'missing clinic');
        $this->refuses(fn () => DB::table('document_numbering_policies')->where('id', $mine->id)->delete(), 'a policy with a counter is retained');
        $this->refuses(fn () => DB::table('document_number_sequences')->delete(), 'counters are never deleted');
        $this->refuses(fn () => DB::table('clinics')->where('id', 41)->delete(), 'a clinic with a counter is retained');
    }

    public function test_field_rules_and_period_must_match_the_policy(): void
    {
        $yearly = $this->policy(41, 'invoice', 'yearly');
        $never = $this->policy(41, 'credit_note', 'never');
        foreach ([['period_key' => 'ALL'], ['period_key' => '1999'], ['period_key' => '3000'], ['period_key' => '20x6'], ['period_key' => '26'], ['period_key' => 'all'],
            ['period_key' => ''], ['period_key' => '2026-01'], ['current_value' => 0], ['current_value' => 2], ['current_value' => -1], ['current_value' => '1x'],
            ['updated_at' => '2026-12-17'], ['updated_at' => '2026-12-17T10:00:00Z'], ['updated_at' => null]] as $bad) {
            $this->refuses(fn () => $this->insert($yearly, $bad), json_encode($bad));
        }
        $this->refuses(fn () => $this->insert($never, ['period_key' => '2026']), 'a year for a policy that never restarts');
        $this->assertSame(0, DB::table('document_number_sequences')->count());

        $this->insert($yearly, ['period_key' => '2026']);
        $this->insert($yearly, ['period_key' => '2027']);
        $this->insert($never);
        $this->refuses(fn () => $this->insert($yearly, ['period_key' => '2026']), 'second counter for the same policy and period');
        $this->assertSame(3, DB::table('document_number_sequences')->count());
    }

    public function test_counters_only_exist_and_move_for_active_policies(): void
    {
        $inactive = $this->policy(41, 'receipt', 'yearly', false);
        $this->refuses(fn () => $this->insert($inactive), 'inactive policy');

        $policy = $this->policy(41, 'invoice', 'yearly');
        $id = $this->insert($policy);
        DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 0]);
        $this->refuses(fn () => DB::table('document_number_sequences')->where('id', $id)->update(['current_value' => 2]), 'advance for an inactive policy');
        $this->refuses(fn () => $this->insert($policy, ['period_key' => '2027']), 'new period for an inactive policy');
        DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);
        DB::table('document_number_sequences')->where('id', $id)->update(['current_value' => 2]);
        $this->assertSame(2, DB::table('document_number_sequences')->where('id', $id)->value('current_value'));
    }

    public function test_counters_only_rise_by_one_and_never_change_identity(): void
    {
        $policy = $this->policy();
        $other = $this->policy(41, 'receipt');
        $id = $this->insert($policy);
        $update = fn (array $values) => fn () => DB::table('document_number_sequences')->where('id', $id)->update($values);

        foreach ([['current_value' => 1], ['current_value' => 3], ['current_value' => 0], ['current_value' => 100], ['clinic_id' => 42], ['numbering_policy_id' => $other->id],
            ['period_key' => '2027'], ['period_key' => 'ALL'], ['id' => 99]] as $bad) {
            $this->refuses($update($bad), json_encode($bad));
        }
        foreach ([2, 3, 4] as $value) {
            DB::table('document_number_sequences')->where('id', $id)->update(['current_value' => $value, 'updated_at' => now()->utc()->format('Y-m-d H:i:s')]);
        }
        $this->refuses($update(['current_value' => 3]), 'going back');
        $this->refuses($update(['current_value' => 4]), 'staying the same');
        $this->assertSame(4, DB::table('document_number_sequences')->where('id', $id)->value('current_value'));
    }

    public function test_model_is_read_only_and_not_mass_assignable(): void
    {
        $sequence = DocumentNumberSequence::factory()->forPolicy($this->policy(), '2026')->create();
        $this->assertSame('2026', $sequence->period_key);
        $this->assertSame(1, $sequence->policy->clinic->id === 41 ? 1 : 0);

        try {
            $sequence->forceFill(['current_value' => 2])->save();
            $this->fail('Expected update refusal.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        try {
            $sequence->delete();
            $this->fail('Expected delete refusal.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        try {
            new DocumentNumberSequence(['current_value' => 9]);
            $this->fail('Expected mass assignment refusal.');
        } catch (MassAssignmentException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, DB::table('document_number_sequences')->value('current_value'));
    }

    public function test_dropping_the_table_is_refused_while_counters_exist(): void
    {
        $this->insert($this->policy());
        $migration = require glob(database_path('migrations/*/2026_12_17_130000_create_document_number_sequences_table.php'))[0];

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_the_policy_lock_sees_the_real_counter_table(): void
    {
        $policy = $this->policy();
        $this->assertSame(0, DB::table('document_number_sequences')->where('numbering_policy_id', $policy->id)->count());
        DocumentNumberSequence::factory()->forPolicy($policy, '2026')->create();
        $this->assertSame(1, DB::table('document_number_sequences')->where('clinic_id', $policy->clinic_id)->where('numbering_policy_id', $policy->id)->count());
    }
}

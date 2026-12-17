<?php

namespace Tests\Feature;

use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use Database\Factories\DocumentNumberingPolicies\DocumentNumberingPolicyFactory;
use Database\Seeders\DocumentNumberingPolicies\DemoDocumentNumberingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DocumentNumberingPolicySchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function branch(int $clinic, string $code = 'MAIN', bool $main = true): int
    {
        $this->ensureClinic($clinic);

        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => 'Test', 'is_main_branch' => $main ? 1 : 0, 'status' => 'draft']);
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function row(int $clinic, array $over = []): array
    {
        return array_merge(['clinic_id' => $clinic, 'branch_id' => null, 'document_type' => 'invoice', 'prefix' => 'INV', 'include_year' => 1,
            'number_width' => 6, 'reset_period' => 'yearly', 'is_active' => 0, 'created_at' => now()->format('Y-m-d H:i:s'), 'updated_at' => now()->format('Y-m-d H:i:s')], $over);
    }

    private function insert(int $clinic, array $over = []): int
    {
        return DB::table('document_numbering_policies')->insertGetId($this->row($clinic, $over));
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

    public function test_table_has_the_approved_columns_indexes_and_runs_on_memory_sqlite(): void
    {
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'document_type', 'prefix', 'include_year', 'number_width', 'reset_period', 'is_active', 'created_at', 'updated_at', 'deleted_at'],
            Schema::getColumnListing('document_numbering_policies'));
        $indexes = collect(DB::select("PRAGMA index_list('document_numbering_policies')"))->pluck('name')->all();
        foreach (['document_numbering_policies_branch', 'document_numbering_policies_type', 'document_numbering_policies_scope'] as $name) {
            $this->assertContains($name, $indexes);
        }
        $this->assertTrue(collect(DB::select("PRAGMA index_list('document_numbering_policies')"))->contains(fn ($i) => $i->unique && str_starts_with($i->name, 'sqlite_autoindex')));
        $this->assertSame('invoice', DocumentNumberingPolicy::factory()->forClinic($this->clinicWithBranch())->create()->document_type->value);
    }

    private function clinicWithBranch(int $clinic = 41): int
    {
        $this->branch($clinic);

        return $clinic;
    }

    public function test_keys_reject_other_clinics_and_missing_records_and_deletes_are_restricted(): void
    {
        $a = $this->branch(41);
        $b = $this->branch(42, 'OTHER');
        $this->insert(41, ['branch_id' => $a]);
        $this->refuses(fn () => $this->insert(41, ['branch_id' => $b, 'document_type' => 'receipt']), 'another clinic branch');
        $this->refuses(fn () => $this->insert(41, ['branch_id' => 9999, 'document_type' => 'receipt']), 'missing branch');
        $this->refuses(fn () => $this->insert(9999, ['document_type' => 'receipt']), 'missing clinic');
        $this->refuses(fn () => DB::table('clinic_branches')->where('id', $a)->delete(), 'branch with a policy is retained');
        $this->refuses(fn () => DB::table('document_numbering_policies')->delete(), 'policies are never deleted');
    }

    public function test_field_rules(): void
    {
        $this->branch(41);
        foreach ([
            ['document_type' => 'voucher'], ['document_type' => 'Invoice'],
            ['prefix' => ''], ['prefix' => 'inv'], ['prefix' => '-INV'], ['prefix' => 'IN V'], ['prefix' => 'IN_V'], ['prefix' => str_repeat('A', 21)],
            ['number_width' => 2], ['number_width' => 13], ['number_width' => '6x'],
            ['reset_period' => 'monthly'], ['reset_period' => 'never', 'include_year' => 2], ['include_year' => 'yes'], ['is_active' => 2],
            ['include_year' => 0, 'reset_period' => 'yearly'],
        ] as $bad) {
            $this->refuses(fn () => $this->insert(41, $bad), json_encode($bad));
        }
        foreach ([['prefix' => 'A'], ['prefix' => str_repeat('9', 20)], ['prefix' => 'KB-INV'], ['number_width' => 3], ['number_width' => 12], ['include_year' => 0, 'reset_period' => 'never']] as $i => $good) {
            $this->insert(41, $good + ['document_type' => ['invoice', 'receipt', 'credit_note', 'refund', 'payment', 'quotation'][$i]]);
        }
        $this->assertSame(6, DB::table('document_numbering_policies')->count());
    }

    public function test_one_non_archived_policy_per_scope_and_restore_is_refused_on_a_clash(): void
    {
        $branch = $this->branch(41);
        $this->branch(42, 'OTHER');
        $first = $this->insert(41);
        $this->refuses(fn () => $this->insert(41, ['prefix' => 'IV2']), 'second clinic-wide invoice policy, even inactive');
        $this->insert(41, ['branch_id' => $branch]);
        $this->refuses(fn () => $this->insert(41, ['branch_id' => $branch, 'prefix' => 'IV3']), 'second branch policy');
        $this->insert(42);
        $this->insert(41, ['document_type' => 'receipt']);

        DB::table('document_numbering_policies')->where('id', $first)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        $replacement = $this->insert(41, ['prefix' => 'IV4']);
        $this->refuses(fn () => DB::table('document_numbering_policies')->where('id', $first)->update(['deleted_at' => null]), 'restore over the replacement');
        DB::table('document_numbering_policies')->where('id', $replacement)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        DB::table('document_numbering_policies')->where('id', $first)->update(['deleted_at' => null]);
        $this->assertNull(DB::table('document_numbering_policies')->where('id', $first)->value('deleted_at'));
    }

    public function test_identity_is_fixed_and_archived_rows_are_frozen_and_inactive(): void
    {
        $branch = $this->branch(41);
        $other = $this->branch(41, 'B2', false);
        $id = $this->insert(41, ['branch_id' => $branch]);
        foreach ([['clinic_id' => 42], ['branch_id' => $other], ['branch_id' => null], ['document_type' => 'receipt'], ['id' => 99], ['created_at' => '2020-01-01 00:00:00']] as $change) {
            $this->refuses(fn () => DB::table('document_numbering_policies')->where('id', $id)->update($change), json_encode($change));
        }
        DB::table('document_numbering_policies')->where('id', $id)->update(['prefix' => 'KB-INV', 'number_width' => 8, 'is_active' => 1, 'updated_at' => now()->format('Y-m-d H:i:s')]);
        $this->refuses(fn () => DB::table('document_numbering_policies')->where('id', $id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]), 'archive while active');
        DB::table('document_numbering_policies')->where('id', $id)->update(['is_active' => 0, 'deleted_at' => now()->format('Y-m-d H:i:s')]);
        $this->refuses(fn () => DB::table('document_numbering_policies')->where('id', $id)->update(['prefix' => 'ZZ']), 'edit an archived policy');
        $this->refuses(fn () => DB::table('document_numbering_policies')->where('id', $id)->update(['is_active' => 1]), 'activate an archived policy');
    }

    public function test_model_casts_scopes_and_formats_numbers(): void
    {
        $branch = $this->branch(41);
        $this->branch(42, 'OTHER');
        $wide = DocumentNumberingPolicy::factory()->forClinic(41)->create();
        $own = DocumentNumberingPolicy::factory()->forClinic(41, $branch)->ofType('receipt', 'KB-RCT')->active()->create();
        $this->branch(41, 'B2', false);
        $other = (int) DB::table('clinic_branches')->where('code', 'B2')->value('id');
        DocumentNumberingPolicy::factory()->forClinic(41, $other)->ofType('refund', 'RF')->create();
        DocumentNumberingPolicy::factory()->forClinic(42)->create();

        $this->assertEqualsCanonicalizing([$wide->id, $own->id], DocumentNumberingPolicy::visibleAt(41, $branch)->pluck('id')->all());
        $this->assertTrue($own->fresh()->is_active);
        $this->assertFalse($wide->fresh()->is_active);
        $this->assertTrue($wide->fresh()->include_year);
        $this->assertSame('INV-2026-000007', $wide->format(7, 2026));
        $this->assertSame('CN-00042', DocumentNumberingPolicy::factory()->make(['prefix' => 'CN', 'include_year' => false, 'number_width' => 5])->format(42));
        $this->assertInstanceOf(DocumentNumberingPolicyFactory::class, DocumentNumberingPolicy::factory());
    }

    private function demoClinics(): void
    {
        foreach ([['DEMO-KABUL', 41], ['DEMO-HERAT', 42]] as [$code, $id]) {
            $this->branch($id);
            DB::table('clinics')->where('id', $id)->update(['code' => $code]);
        }
    }

    public function test_demo_seeder_is_idempotent_audited_and_text_free(): void
    {
        $this->demoClinics();
        app()->call([app(DemoDocumentNumberingPolicySeeder::class), 'run']);
        app()->call([app(DemoDocumentNumberingPolicySeeder::class), 'run']);

        $this->assertSame(10, DocumentNumberingPolicy::count());
        $this->assertSame(10, DB::table('audit_logs')->where('action', 'document_numbering_policy.created')->count());
        $this->assertSame(['KB-INV'], DocumentNumberingPolicy::where('clinic_id', 41)->whereNotNull('branch_id')->pluck('prefix')->all());
        $this->assertSame(['HR-INV'], DocumentNumberingPolicy::where('clinic_id', 42)->whereNotNull('branch_id')->pluck('prefix')->all());
        $this->assertSame(['quotation'], DocumentNumberingPolicy::where('clinic_id', 41)->where('is_active', false)->get()->map->document_type->map->value->all());
        $this->assertSame(4, DocumentNumberingPolicy::where('clinic_id', 41)->where('is_active', true)->count());

    }

    public function test_demo_seeder_does_not_recreate_an_archived_policy(): void
    {
        $this->demoClinics();
        app()->call([app(DemoDocumentNumberingPolicySeeder::class), 'run']);
        $quote = DocumentNumberingPolicy::where(['clinic_id' => 41, 'document_type' => 'quotation'])->first();
        $this->assertFalse($quote->is_active);
        DB::table('document_numbering_policies')->where('id', $quote->id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        app()->call([app(DemoDocumentNumberingPolicySeeder::class), 'run']);
        $this->assertSame(10, DocumentNumberingPolicy::withTrashed()->count());
        $this->assertSame(9, DocumentNumberingPolicy::count());
    }

    public function test_demo_seeder_rolls_back_when_audit_storage_fails(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_policy_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'document_numbering_policy.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            app()->call([app(DemoDocumentNumberingPolicySeeder::class), 'run']);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('document_numbering_policies')->count());
        }
    }
}

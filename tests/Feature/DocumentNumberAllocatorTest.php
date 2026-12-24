<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Models\Branches\ClinicBranch;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\DocumentNumberSequences\DocumentNumberAllocator;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use OverflowException;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class DocumentNumberAllocatorTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function branch(int $clinic, string $zone = 'UTC', string $status = 'draft'): ClinicBranch
    {
        $this->ensureClinic($clinic);

        return ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'B'.random_int(10, 99999),
            'name' => 'Test branch', 'status' => $status, 'time_zone' => $zone]));
    }

    /** @param array<string, mixed> $over */
    private function policy(int $clinic, ?int $branch = null, string $type = 'invoice', array $over = []): DocumentNumberingPolicy
    {
        $policy = DocumentNumberingPolicy::factory()->forClinic($clinic, $branch)->state(array_merge(['document_type' => $type, 'prefix' => strtoupper(substr($type, 0, 3))], $over))->create();
        DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);

        return $policy->fresh();
    }

    private function allocate(ClinicBranch $branch, string $type = 'invoice', string $at = '2026-12-17 10:00:00'): string
    {
        return app(DocumentNumberAllocator::class)->allocate($branch->clinic_id, $branch->id, DocumentType::from($type), Carbon::parse($at, 'UTC'));
    }

    public function test_numbers_count_up_per_policy_and_never_skip(): void
    {
        $branch = $this->branch(41);
        $this->policy(41);
        $this->policy(41, null, 'receipt', ['prefix' => 'RCT', 'number_width' => 4]);

        $this->assertSame(['INV-2026-000001', 'INV-2026-000002', 'INV-2026-000003'], [$this->allocate($branch), $this->allocate($branch), $this->allocate($branch)]);
        $this->assertSame('RCT-2026-0001', $this->allocate($branch, 'receipt'));
        $this->assertSame('INV-2026-000004', $this->allocate($branch));
        $this->assertSame([4, 1], DB::table('document_number_sequences')->orderBy('id')->pluck('current_value')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2, DB::table('document_number_sequences')->count());
    }

    public function test_a_rolled_back_document_gives_its_number_back_and_a_repeat_is_safe(): void
    {
        $branch = $this->branch(41);
        $this->policy(41);
        $this->assertSame('INV-2026-000001', $this->allocate($branch));

        DB::beginTransaction();
        $this->assertSame('INV-2026-000002', $this->allocate($branch));
        $this->assertSame('INV-2026-000003', $this->allocate($branch));
        DB::rollBack();

        $this->assertSame(1, (int) DB::table('document_number_sequences')->value('current_value'));
        $this->assertSame('INV-2026-000002', $this->allocate($branch));

        // A first-ever number rolled back removes the counter and its audit with it, and the retry creates them again.
        $second = $this->branch(41);
        $this->policy(41, $second->id, 'receipt', ['prefix' => 'RCT']);
        DB::beginTransaction();
        $this->assertSame('RCT-2026-000001', $this->allocate($second, 'receipt'));
        DB::rollBack();
        $this->assertSame(0, DB::table('document_number_sequences')->where('clinic_id', 41)->count() - 1);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'document_number_sequence.created')->count() - 1);
        $this->assertSame('RCT-2026-000001', $this->allocate($second, 'receipt'));
    }

    public function test_it_refuses_to_run_outside_a_transaction(): void
    {
        $branch = $this->branch(41);
        $this->policy(41);
        DB::rollBack(0);

        try {
            $this->allocate($branch);
            $this->fail('Expected refusal outside a transaction.');
        } catch (LogicException $error) {
            $this->assertStringContainsString('inside the document transaction', $error->getMessage());
        } finally {
            DB::beginTransaction();
        }
    }

    public function test_the_branch_policy_wins_and_clinic_wide_is_the_fallback(): void
    {
        $main = $this->branch(41);
        $other = $this->branch(41);
        $this->policy(41, null, 'invoice', ['prefix' => 'WIDE']);
        $this->policy(41, $main->id, 'invoice', ['prefix' => 'MAIN']);

        $this->assertSame('MAIN-2026-000001', $this->allocate($main));
        $this->assertSame('WIDE-2026-000001', $this->allocate($other));
        $this->assertSame('MAIN-2026-000002', $this->allocate($main));
        $this->assertSame('WIDE-2026-000002', $this->allocate($other));

        // Switching the branch policy off sends that branch back to the clinic-wide policy.
        DB::table('document_numbering_policies')->where('prefix', 'MAIN')->update(['is_active' => 0]);
        $this->assertSame('WIDE-2026-000003', $this->allocate($main));
    }

    public function test_a_new_year_restarts_a_yearly_policy_in_the_branch_time_zone_but_not_a_never_policy(): void
    {
        $kabul = $this->branch(41, 'Asia/Kabul');
        $this->policy(41);
        $this->policy(41, null, 'credit_note', ['prefix' => 'CN', 'include_year' => false, 'number_width' => 5, 'reset_period' => 'never']);

        $this->assertSame('INV-2026-000001', $this->allocate($kabul, 'invoice', '2026-12-31 18:00:00'));
        // 19:30 UTC on 31 December is 00:00 on 1 January in Kabul (UTC+4:30).
        $this->assertSame('INV-2027-000001', $this->allocate($kabul, 'invoice', '2026-12-31 19:30:00'));
        $this->assertSame('INV-2027-000002', $this->allocate($kabul, 'invoice', '2027-03-01 08:00:00'));
        $this->assertSame('INV-2026-000002', $this->allocate($kabul, 'invoice', '2026-06-01 08:00:00'));
        $this->assertSame(['2026' => 2, '2027' => 2], DB::table('document_number_sequences')->whereIn('period_key', ['2026', '2027'])->pluck('current_value', 'period_key')->map(fn ($v) => (int) $v)->all());

        $this->assertSame('CN-00001', $this->allocate($kabul, 'credit_note', '2026-12-31 18:00:00'));
        $this->assertSame('CN-00002', $this->allocate($kabul, 'credit_note', '2027-06-01 08:00:00'));
        $this->assertSame('ALL', DB::table('document_number_sequences')->whereRaw('period_key NOT GLOB \'2*\'')->value('period_key'));
    }

    public function test_it_refuses_when_there_is_no_active_policy_or_the_branch_is_not_the_clinics(): void
    {
        $branch = $this->branch(41);
        $foreign = $this->branch(42);
        $inactive = $this->policy(41, null, 'receipt', ['prefix' => 'RCT']);
        DB::table('document_numbering_policies')->where('id', $inactive->id)->update(['is_active' => 0]);
        $this->policy(42);

        foreach (['invoice', 'receipt', 'refund'] as $type) {
            try {
                $this->allocate($branch, $type);
                $this->fail("Expected no policy for $type.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        // Another clinic's active policy is never used, and a branch must belong to the stated clinic.
        $this->assertSame('INV-2026-000001', $this->allocate($foreign));
        try {
            $this->allocate($branch);
            $this->fail('Clinic 41 has no invoice policy.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(ModelNotFoundException::class);
        app(DocumentNumberAllocator::class)->allocate(41, $foreign->id, DocumentType::Invoice, Carbon::now());
    }

    public function test_a_closed_branch_issues_nothing(): void
    {
        $branch = $this->branch(41);
        $this->policy(41);
        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'closed']);

        $this->expectException(DomainException::class);
        $this->allocate($branch->fresh());
    }

    public function test_a_counter_never_outgrows_the_width(): void
    {
        $branch = $this->branch(41);
        $this->policy(41, null, 'invoice', ['number_width' => 3, 'include_year' => false, 'reset_period' => 'never']);
        for ($n = 1; $n <= 999; $n++) {
            $number = $this->allocate($branch);
        }
        $this->assertSame('INV-999', $number);

        try {
            $this->allocate($branch);
            $this->fail('Expected exhaustion.');
        } catch (OverflowException) {
            $this->assertSame(999, (int) DB::table('document_number_sequences')->value('current_value'));
        }
    }

    public function test_only_the_first_number_of_a_period_is_audited_without_free_text(): void
    {
        $branch = $this->branch(41);
        $policy = $this->policy(41);
        foreach (range(1, 5) as $ignored) {
            $this->allocate($branch);
        }
        $this->allocate($branch, 'invoice', '2027-01-05 08:00:00');

        $events = DB::table('audit_logs')->where('action', 'document_number_sequence.created')->get();
        $this->assertCount(2, $events);
        $this->assertSame([41, 41], $events->pluck('clinic_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['console'], $events->pluck('source')->unique()->values()->all());
        $changes = DB::table('audit_log_changes')->where('audit_log_id', $events[0]->id)->pluck('new_value', 'field')->all();
        $this->assertSame(['numbering_policy_id' => (string) $policy->id, 'period_key' => '2026'], $changes);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', '%document_number%')->where('action', '<>', 'document_number_sequence.created')->count());
    }

    public function test_a_failed_audit_rolls_the_first_number_back(): void
    {
        $branch = $this->branch(41);
        $this->policy(41);
        DB::unprepared("CREATE TRIGGER fail_sequence_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'document_number_sequence.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");

        try {
            DB::transaction(fn () => $this->allocate($branch));
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('document_number_sequences')->count());
        }
    }

    public function test_nothing_exposes_the_counters_directly(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertDoesNotMatchRegularExpression('/sequence/i', $route->uri(), $route->uri());
            $this->assertDoesNotMatchRegularExpression('/DocumentNumberSequence/', $route->getActionName(), $route->uri());
        }
        $files = (new Finder)->files()->in([app_path('Http'), base_path('routes'), resource_path('js')])->name(['*.php', '*.ts', '*.tsx']);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('document_number_sequences', $file->getContents(), $file->getRelativePathname());
            $this->assertStringNotContainsString('DocumentNumberSequence', $file->getContents(), $file->getRelativePathname());
        }
        $codes = array_column(config('permissions.definitions'), 'code');
        $this->assertSame([], array_filter($codes, fn ($code) => str_contains($code, 'sequence')));
    }

    public function test_policy_listing_never_contains_counter_data(): void
    {
        $branch = $this->branch(41);
        $this->policy(41);
        $this->allocate($branch);
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 41, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'seq_view', 'name' => 'Viewer', 'scope' => 'clinic', 'clinic_id' => 41, 'is_system' => false]);
        $permission = Permission::query()->where('code', Permission::VIEW_DOCUMENT_NUMBERING_POLICIES)->first()
            ?? Permission::factory()->create(['code' => Permission::VIEW_DOCUMENT_NUMBERING_POLICIES]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);

        $json = $this->actingAs($user)->getJson("/clinics/41/branches/{$branch->id}/document-numbering-policies")->assertOk()->getContent();
        foreach (['current_value', 'period_key', 'last_value', 'numbering_policy_id', 'sequence'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
    }
}

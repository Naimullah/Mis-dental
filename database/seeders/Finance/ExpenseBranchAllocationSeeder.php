<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: each recorded expense without a split is put wholly on its own branch.
 * Local and test SQLite only.
 */
final class ExpenseBranchAllocationSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $expenses = DB::table('expenses as e')
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'e.clinic_id')->on('b.id', '=', 'e.branch_id'))
            ->where('e.status', 'recorded')->whereNull('e.deleted_at')->where('b.status', 'active')
            ->whereNotExists(fn ($query) => $query->from('expense_branch_allocations as a')->whereColumn('a.clinic_id', 'e.clinic_id')->whereColumn('a.expense_id', 'e.id'))
            ->orderBy('e.id')->get(['e.id', 'e.clinic_id', 'e.branch_id']);
        foreach ($expenses as $expense) {
            DB::transaction(function () use ($expense): void {
                DB::table('expense_branch_allocations')->insert([
                    'clinic_id' => $expense->clinic_id, 'expense_id' => $expense->id, 'branch_id' => $expense->branch_id, 'share_percent' => '100',
                ]);
                app(AuditTrail::class)->record('clinic.expense_branch_allocation_created', 'expense', $expense->id, null, source: 'console', clinicId: $expense->clinic_id, scope: 'clinic');
            });
        }
    }
}

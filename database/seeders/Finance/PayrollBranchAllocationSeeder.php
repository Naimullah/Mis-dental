<?php

namespace Database\Seeders\Finance;

use App\Models\Clinics\Clinic;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\PayrollBranchAllocations;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: the whole cost of each unallocated draft payroll goes to the first branch
 * that qualifies. Local and test SQLite only.
 */
final class PayrollBranchAllocationSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $drafts = DB::table('payrolls as p')->where('p.status', 'draft')
            ->whereNotExists(fn ($query) => $query->from('payroll_branch_allocations as a')->whereColumn('a.payroll_id', 'p.id'))
            ->orderBy('p.id')->get(['p.id', 'p.clinic_id', 'p.period_id', 'p.employee_id']);
        foreach ($drafts as $draft) {
            DB::transaction(function () use ($draft): void {
                $clinic = Clinic::query()->whereKey($draft->clinic_id)->firstOrFail();
                $branch = app(PayrollBranchAllocations::class)->eligibleBranches($clinic, (int) $draft->period_id, (int) $draft->employee_id)[0] ?? null;
                if ($branch === null) {
                    return;
                }
                DB::table('payroll_branch_allocations')->insert([
                    'clinic_id' => $clinic->id, 'payroll_id' => $draft->id, 'branch_id' => $branch, 'share_percent' => 100,
                ]);
                app(AuditTrail::class)->record('clinic.payroll_branch_allocation_created', 'payroll', $draft->id, null, source: 'console', clinicId: $clinic->id, scope: 'clinic');
            });
        }
    }
}

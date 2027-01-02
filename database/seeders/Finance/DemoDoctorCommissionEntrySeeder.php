<?php

namespace Database\Seeders\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Services\Finance\CommissionSources;
use App\Services\Finance\DoctorCommissionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in: use only the demo allocation, a single approved contract and its authorized collector. */
final class DemoDoctorCommissionEntrySeeder extends Seeder
{
    public function run(CommissionSources $sources, DoctorCommissionService $service): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('Demo commissions require local or testing.');
        }
        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            foreach (ClinicBranch::where('clinic_id', $clinic)->get() as $branch) {
                $allocation = $sources->allocations($branch)->where('p.receipt_no', 'DEMO-087')->where('i.invoice_no', 'DEMO-087')
                    ->whereNotNull('p.received_by')->orderBy('a.id')->first(['a.id', 'p.received_by']);
                if (! $allocation || DB::table('doctor_commission_entries')->where(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'payment_allocation_id' => $allocation->id])->exists()) {
                    continue;
                }
                $match = $sources->choices($branch, 'DEMO-087')['allocations']->firstWhere('id', $allocation->id);
                if ($match?->contract_id) {
                    $service->accrue(User::query()->whereKey($allocation->received_by)->firstOrFail(), $branch, $allocation->id, $match->contract_id);
                }
            }
        }
    }
}

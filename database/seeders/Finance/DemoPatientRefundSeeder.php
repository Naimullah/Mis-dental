<?php

namespace Database\Seeders\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Policies\PatientRefundPolicy;
use App\Services\Finance\PatientRefundService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * One requested refund per demo clinic, only where a demo payment is posted, its receiver may request refunds, it has
 * unallocated money and the branch can number one. Otherwise nothing is written.
 */
class DemoPatientRefundSeeder extends Seeder
{
    public function run(PatientRefundService $service, PatientRefundPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo refunds require local or testing.');
        }

        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            if (DB::table('patient_refunds')->where('clinic_id', $clinic)->exists()) {
                continue;
            }
            $payment = DB::table('patient_payments')->where('clinic_id', $clinic)->where('status', 'posted')->whereNotNull('received_by')
                ->orderBy('id')->first(['id', 'collected_at_branch_id', 'financial_account_id', 'received_by']);
            if (! $payment) {
                continue;
            }
            $branch = ClinicBranch::query()->where('clinic_id', $clinic)->whereKey($payment->collected_at_branch_id)->firstOrFail();
            $actor = User::query()->whereKey($payment->received_by)->firstOrFail();
            if (! $policy->abilities($actor, $branch)['create']) {
                continue;
            }
            try {
                $service->create($actor, $branch, ['payment_id' => $payment->id, 'financial_account_id' => $payment->financial_account_id,
                    'amount' => '1', 'reason' => 'Demo refund', 'idempotency_key' => 'demo-refund-172']);
            } catch (ValidationException) {
                // No numbering policy, no unallocated money, or the account is no longer available.
                continue;
            }
        }
    }
}

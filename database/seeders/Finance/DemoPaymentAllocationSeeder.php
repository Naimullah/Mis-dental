<?php

namespace Database\Seeders\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Services\Finance\PaymentAllocationService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoPaymentAllocationSeeder extends Seeder
{
    // Opt in with an authorized collector, a posted DEMO-087 receipt and issued DEMO-087 invoice.
    public function run(PaymentAllocationService $service): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('Demo allocations require local or testing.');
        }
        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            DB::transaction(function () use ($clinic, $service) {
                $payment = DB::table('patient_payments')->where('clinic_id', $clinic)->where('receipt_no', 'DEMO-087')
                    ->where('status', 'posted')->whereNotNull('received_by')->lockForUpdate()->first();
                if (! $payment || DB::table('payment_allocations')->where('clinic_id', $clinic)->where('payment_id', $payment->id)->exists()) {
                    return;
                }
                $invoice = DB::table('invoices')->where('clinic_id', $clinic)->where('branch_id', $payment->collected_at_branch_id)
                    ->where('invoice_no', 'DEMO-087')->where('status', 'issued')->value('id');
                if ($invoice) {
                    $branch = ClinicBranch::where('clinic_id', $clinic)->findOrFail($payment->collected_at_branch_id);
                    $service->apply(User::findOrFail($payment->received_by), $branch, [
                        'payment_id' => $payment->id, 'invoice_id' => $invoice, 'applied_amount' => '1',
                    ]);
                }
            });
        }
    }
}

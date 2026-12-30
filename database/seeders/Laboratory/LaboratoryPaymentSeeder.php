<?php

namespace Database\Seeders\Laboratory;

use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Users\User;
use App\Services\Laboratory\LaboratoryPayments;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt in after a clinic user approves the demo invoice. Never grant permissions or move money. */
final class LaboratoryPaymentSeeder extends Seeder
{
    public function run(LaboratoryPayments $payments): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        foreach (LaboratoryInvoice::where(['invoice_no' => 'DEMO-INV', 'status' => 'approved', 'currency_code' => 'AFN'])->get() as $bill) {
            $clinic = Clinic::findOrFail($bill->clinic_id);
            $actor = User::find($bill->approved_by);
            $account = DB::table('financial_accounts')->where(['clinic_id' => $clinic->id, 'code' => 'CASH-AFN', 'currency_code' => 'AFN',
                'is_active' => true])->whereNull('deleted_at')->value('id');
            if (! $actor || ! $account || ! DB::table('dental_laboratories')->where(['id' => $bill->laboratory_id,
                'clinic_id' => $clinic->id, 'code' => 'DEMO-LAB'])->exists() || $payments->rows($bill)->exists()) {
                continue;
            }

            $payments->save($actor, $clinic, $bill->id, [
                'financial_account_id' => $account, 'amount' => $bill->total_amount, 'paid_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'payment_no' => 'DEMO-LP-'.$bill->id, 'idempotency_key' => 'demo-laboratory-'.$bill->id,
            ]);
        }
    }
}

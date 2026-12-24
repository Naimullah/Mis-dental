<?php

namespace Database\Seeders\Finance;

use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentMethod;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoPatientPaymentSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('Demo payments require local or testing.');
        }
        DB::transaction(function () use ($audit) {
            $method = PaymentMethod::active()->orderBy('code')->value('code');
            if (! $method) {
                return;
            }
            $rows = DB::table('patients as p')->join('clinics as c', 'c.id', '=', 'p.clinic_id')->join('clinic_branches as b', 'b.clinic_id', '=', 'c.id')->whereIn('c.code', ['DEMO-KABUL', 'DEMO-HERAT'])->where('p.patient_no', 'PT-000001')->where('p.status', 'active')->where('b.is_main_branch', true)->where('b.status', '!=', 'closed')->get(['p.id as patient_id', 'c.id as clinic_id', 'b.id as collected_at_branch_id', 'b.legal_entity_id']);
            foreach ($rows as $r) {
                $key = ['clinic_id' => $r->clinic_id, 'idempotency_key' => 'demo-payment-086'];
                if (PatientPayment::where($key)->exists()) {
                    continue;
                }
                $account = DB::table('financial_accounts')->where('clinic_id', $r->clinic_id)->where('legal_entity_id', $r->legal_entity_id)->where('currency_code', 'AFN')->where('is_active', true)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $r->collected_at_branch_id))->orderBy('id')->value('id');
                if (! $account) {
                    continue;
                }
                $payment = PatientPayment::factory()->create($key + ['patient_id' => $r->patient_id, 'collected_at_branch_id' => $r->collected_at_branch_id, 'financial_account_id' => $account, 'payment_method' => $method, 'receipt_no' => 'DEMO-086']);
                $audit->record('patient_payment.create', 'patient_payment', $payment->getKey(), source: 'console', clinicId: $r->clinic_id, scope: 'clinic');
            }
        });
    }
}

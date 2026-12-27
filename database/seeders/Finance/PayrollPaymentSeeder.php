<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: a pending payment for each approved payroll that has a matching account and
 * no payment. Nothing is posted. Local and test SQLite only.
 */
final class PayrollPaymentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $payrolls = DB::table('payrolls as p')
            ->join('payroll_periods as r', fn ($join) => $join->on('r.clinic_id', '=', 'p.clinic_id')->on('r.id', '=', 'p.period_id'))
            ->where('p.status', 'approved')->where('p.net_snapshot', '>', 0)
            ->whereNotExists(fn ($query) => $query->from('payroll_payments as x')->whereColumn('x.clinic_id', 'p.clinic_id')->whereColumn('x.payroll_id', 'p.id'))
            ->orderBy('p.id')->get(['p.id', 'p.clinic_id', 'p.currency_code', 'p.net_snapshot', 'r.legal_entity_id', 'r.payment_due_on']);
        foreach ($payrolls as $payroll) {
            $account = DB::table('financial_accounts')->where('clinic_id', $payroll->clinic_id)->where('legal_entity_id', $payroll->legal_entity_id)
                ->where('currency_code', $payroll->currency_code)->where('is_active', true)->whereNull('deleted_at')->orderBy('id')->value('id');
            if ($account === null) {
                continue;
            }
            DB::transaction(function () use ($payroll, $account): void {
                $number = DB::table('payroll_payments')->where('clinic_id', $payroll->clinic_id)->count() + 1;
                $id = DB::table('payroll_payments')->insertGetId([
                    'clinic_id' => $payroll->clinic_id, 'payroll_id' => $payroll->id, 'financial_account_id' => $account,
                    'payment_no' => 'PP-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT), 'amount' => $payroll->net_snapshot,
                    'currency_code' => $payroll->currency_code, 'paid_at' => $payroll->payment_due_on.' 00:00:00', 'idempotency_key' => 'demo-'.$payroll->id,
                ]);
                app(AuditTrail::class)->record('clinic.payroll_payment_created', 'payroll_payment', $id, null, source: 'console', clinicId: $payroll->clinic_id, scope: 'clinic');
            });
        }
    }
}

<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: a pending payment for each approved expense that has a matching account and
 * no payment. Nothing is posted. Local and test SQLite only.
 */
final class ExpensePaymentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $expenses = DB::table('expenses as e')
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'e.clinic_id')->on('b.id', '=', 'e.branch_id'))
            ->where('e.status', 'approved')->whereNull('e.deleted_at')
            ->whereNotExists(fn ($query) => $query->from('expense_payments as x')->whereColumn('x.clinic_id', 'e.clinic_id')->whereColumn('x.expense_id', 'e.id'))
            ->orderBy('e.id')->get(['e.id', 'e.clinic_id', 'e.branch_id', 'e.currency_code', 'e.amount', 'e.expense_date', 'b.legal_entity_id']);
        foreach ($expenses as $expense) {
            $account = DB::table('financial_accounts')->where('clinic_id', $expense->clinic_id)->where('legal_entity_id', $expense->legal_entity_id)
                ->where('currency_code', $expense->currency_code)->where('is_active', true)->whereNull('deleted_at')
                ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $expense->branch_id))->orderBy('id')->value('id');
            if ($account === null) {
                continue;
            }
            DB::transaction(function () use ($expense, $account): void {
                $id = DB::table('expense_payments')->insertGetId([
                    'clinic_id' => $expense->clinic_id, 'expense_id' => $expense->id, 'financial_account_id' => $account,
                    'amount' => $expense->amount, 'currency_code' => $expense->currency_code,
                    'paid_at' => substr($expense->expense_date, 0, 10).' 00:00:00', 'idempotency_key' => 'demo-'.$expense->id,
                ]);
                app(AuditTrail::class)->record('clinic.expense_payment_created', 'expense_payment', $id, null, source: 'console', clinicId: $expense->clinic_id, scope: 'clinic');
            });
        }
    }
}

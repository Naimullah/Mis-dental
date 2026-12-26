<?php

namespace Database\Seeders\Finance;

use App\Models\Clinics\Clinic;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\PayrollAmounts;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: one allowance on each draft payroll that has no line yet.
 * Local and test SQLite only.
 */
final class PayrollItemSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $drafts = DB::table('payrolls as p')->where('p.status', 'draft')
            ->whereNotExists(fn ($query) => $query->from('payroll_items as i')->whereColumn('i.payroll_id', 'p.id'))
            ->orderBy('p.id')->get(['p.id', 'p.clinic_id', 'p.period_id', 'p.employee_id']);
        foreach ($drafts as $draft) {
            DB::transaction(function () use ($draft): void {
                $clinic = Clinic::query()->whereKey($draft->clinic_id)->firstOrFail();
                $period = DB::table('payroll_periods')->where('id', $draft->period_id)->where('status', 'processing')->first();
                if (! $period) {
                    return;
                }
                $id = DB::table('payroll_items')->insertGetId([
                    'clinic_id' => $clinic->id, 'payroll_id' => $draft->id, 'item_type' => 'allowance',
                    'description' => 'Demo transport allowance', 'amount' => '500',
                ]);
                DB::table('payrolls')->where('id', $draft->id)
                    ->update(app(PayrollAmounts::class)->calculate($clinic, $period, $draft->employee_id, $draft->id));
                app(AuditTrail::class)->record('clinic.payroll_item_created', 'payroll_item', $id, null, source: 'console', clinicId: $clinic->id, scope: 'clinic');
            });
        }
    }
}

<?php

namespace Database\Seeders\Finance;

use App\Models\Clinics\Clinic;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\PayrollAmounts;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opt-in demo data: a draft for every eligible employee of each processing period.
 * Local and test SQLite only. Employees without a covering approved salary are skipped.
 */
final class PayrollSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        $amounts = app(PayrollAmounts::class);
        foreach (DB::table('payroll_periods')->where('status', 'processing')->whereNull('deleted_at')->orderBy('id')->get() as $period) {
            $clinic = Clinic::query()->whereKey($period->clinic_id)->firstOrFail();
            $preparer = DB::table('user_branch_memberships as m')
                ->join('user_branch_roles as ur', 'ur.membership_id', '=', 'm.id')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->where('m.clinic_id', $clinic->id)->where('m.status', 'active')->where('r.code', 'clinic_admin')->orderBy('m.user_id')->value('m.user_id');
            if ($preparer === null) {
                continue;
            }
            foreach (DB::table('employees')->where('clinic_id', $clinic->id)->orderBy('id')->pluck('id') as $employee) {
                if (DB::table('payrolls')->where(['clinic_id' => $clinic->id, 'period_id' => $period->id, 'employee_id' => $employee])->exists()) {
                    continue;
                }
                try {
                    $values = $amounts->calculate($clinic, $period, (int) $employee, '0');
                } catch (ValidationException) {
                    continue;
                }
                DB::transaction(function () use ($clinic, $period, $employee, $values, $preparer): void {
                    $id = DB::table('payrolls')->insertGetId($values + [
                        'clinic_id' => $clinic->id, 'period_id' => $period->id, 'employee_id' => $employee,
                        'status' => 'draft', 'prepared_by' => $preparer,
                    ]);
                    app(AuditTrail::class)->record('clinic.payroll_created', 'payroll', $id, null, source: 'console', clinicId: $clinic->id, scope: 'clinic');
                });
            }
        }
    }
}

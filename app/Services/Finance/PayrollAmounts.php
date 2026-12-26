<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Who can be paid for a period, and how much. Gross is the approved salary structure plus the
 * earning lines; the deduction is the sum of the deduction lines. Neither total is typed.
 */
final class PayrollAmounts
{
    /**
     * @param  stdClass  $period  a payroll_periods row of this clinic
     * @return array{currency_code: string, gross_snapshot: string, deduction_snapshot: string, net_snapshot: string}
     */
    public function calculate(Clinic $clinic, stdClass $period, int $employeeId, ?int $payrollId = null): array
    {
        $employee = DB::table('employees')->where('clinic_id', $clinic->id)->where('id', $employeeId)->first(['status']);
        if (! $employee) {
            $this->fail('employee_id', 'Choose an employee of this clinic.');
        }
        if (! in_array($employee->status, ['active', 'on_leave'], true)) {
            $this->fail('employee_id', 'Only active or on-leave employees can be paid.');
        }
        $assigned = DB::table('employee_branch_assignments as a')
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'a.clinic_id')->on('b.id', '=', 'a.branch_id'))
            ->where('a.clinic_id', $clinic->id)->where('a.employee_id', $employeeId)->where('a.status', '<>', 'cancelled')
            ->where('b.legal_entity_id', $period->legal_entity_id)->where('a.starts_on', '<=', $period->end_date)
            ->where(fn ($query) => $query->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $period->start_date))
            ->exists();
        if (! $assigned) {
            $this->fail('employee_id', 'This employee has no branch assignment in the legal entity of the period.');
        }

        // Approved periods of one employee never overlap, so at most one row covers the whole period.
        $salary = DB::table('employee_salary_structures')->where('clinic_id', $clinic->id)->where('employee_id', $employeeId)
            ->whereNull('deleted_at')->whereNotNull('approved_by')->where('effective_from', '<=', $period->start_date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $period->end_date))
            ->first(['currency_code', DB::raw('CAST(base_salary AS TEXT) as base'), DB::raw('CAST(fixed_allowance AS TEXT) as allowance')]);
        if (! $salary) {
            $this->fail('employee_id', 'No approved salary structure covers the whole period. Salaries are not prorated.');
        }
        $minor = DB::table('currencies')->where('code', $salary->currency_code)->where('is_active', true)->value('minor_units');
        $scale = $minor === null ? -1 : (int) $minor;
        if ($scale < 0 || $scale > 4) {
            $this->fail('employee_id', 'The salary currency is not available.');
        }

        $round = fn (string $value): BigDecimal => BigDecimal::of($value)->toScale($scale, RoundingMode::HalfUp);
        $gross = $round($salary->base)->plus($round($salary->allowance));
        $less = $round('0');
        $lines = $payrollId === null ? [] : DB::table('payroll_items')->where('clinic_id', $clinic->id)->where('payroll_id', $payrollId)
            ->get(['item_type', 'commission_entry_id', DB::raw('CAST(amount AS TEXT) as value')]);
        foreach ($lines as $line) {
            if ($line->commission_entry_id !== null
                && DB::table('doctor_commission_entries')->where('id', $line->commission_entry_id)->value('currency_code') !== $salary->currency_code) {
                $this->fail('employee_id', 'A commission line is in another currency than the salary.');
            }
            if ($line->item_type === 'deduction') {
                $less = $less->plus($round($line->value));
            } else {
                $gross = $gross->plus($round($line->value));
            }
        }
        if ($gross->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('employee_id', 'The salary is too large to record.');
        }
        if ($less->isGreaterThan($gross)) {
            $this->fail('amount', 'The deduction cannot be more than the gross pay.');
        }

        return [
            'currency_code' => $salary->currency_code,
            'gross_snapshot' => (string) $gross->toScale(4),
            'deduction_snapshot' => (string) $less->toScale(4),
            'net_snapshot' => (string) $gross->minus($less)->toScale(4),
        ];
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}

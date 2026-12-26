<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use stdClass;

/** Who can be paid for a period, and how much. Gross always comes from the approved salary structure. */
final class PayrollAmounts
{
    /**
     * @param  stdClass  $period  a payroll_periods row of this clinic
     * @return array{currency_code: string, gross_snapshot: string, deduction_snapshot: string, net_snapshot: string}
     */
    public function calculate(Clinic $clinic, stdClass $period, int $employeeId, #[SensitiveParameter] string $deduction): array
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
        if (! preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,12})?\z/', $deduction)) {
            $this->fail('deduction_snapshot', 'Enter a deduction of zero or more.');
        }

        $round = fn (string $value): BigDecimal => BigDecimal::of($value)->toScale($scale, RoundingMode::HalfUp);
        $gross = $round($salary->base)->plus($round($salary->allowance));
        $less = $round($deduction);
        if ($gross->isGreaterThanOrEqualTo('1000000000000000')) {
            $this->fail('employee_id', 'The salary is too large to record.');
        }
        if ($less->isGreaterThan($gross)) {
            $this->fail('deduction_snapshot', 'The deduction cannot be more than the gross pay.');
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

<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The clinic and payroll come from the route. Branch and total rules are the service's job. */
final class PayrollBranchAllocationRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'shares' => ['required', 'array', 'list', 'max:100'],
            'shares.*.branch_id' => ['required', 'integer', 'min:1', 'distinct'],
            'shares.*.share_percent' => ['required', 'regex:/\A[0-9]{1,3}(\.[0-9]{1,5})?\z/'],
            'clinic_id' => ['missing'],
            'payroll_id' => ['missing'],
        ];
    }
}

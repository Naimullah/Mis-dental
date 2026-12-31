<?php

namespace App\Http\Requests\Patients;

use App\Enums\PatientBranchRequestStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Policies\PatientBranchRequestEventPolicy;
use App\Services\Patients\PatientBranchRequestEvents;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PatientBranchRequestEventRequest extends FormRequest
{
    public function authorize(PatientBranchRequestEventPolicy $policy): bool
    {
        $branch = $this->route('branch');
        $clinic = $this->route('clinic');

        return $branch instanceof ClinicBranch && $clinic instanceof Clinic && (int) $branch->clinic_id === (int) $clinic->id
            && $policy->view($this->user(), $branch);
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'event' => ['nullable', 'string', Rule::in(PatientBranchRequestEvents::TYPES)],
            'status' => ['nullable', Rule::enum(PatientBranchRequestStatus::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('from'), 'after_or_equal:from')],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}

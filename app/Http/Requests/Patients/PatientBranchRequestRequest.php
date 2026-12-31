<?php

namespace App\Http\Requests\Patients;

use App\Enums\PatientBranchRequestPurpose;
use App\Enums\PatientBranchRequestType;
use App\Models\Branches\ClinicBranch;
use App\Policies\PatientBranchRequestPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Draft creation, draft edits and the named actions. The route middleware and the service authorize. */
final class PatientBranchRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('patient_no'))) {
            $this->merge(['patient_no' => mb_strtoupper(trim($this->input('patient_no')))]);
        }
        if (is_string($this->input('reason'))) {
            $reason = trim($this->input('reason'));
            $this->merge(['reason' => $reason === '' ? null : SafeText::normalize($reason)]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        // Set by the server only.
        $server = array_fill_keys([
            'clinic_id', 'patient_id', 'source_branch_id', 'status', 'requested_by', 'requested_at', 'reviewed_by', 'reviewed_at',
            'accepted_at', 'completed_at', 'expires_at', 'accepted_access_grant_id', 'cross_border_approval_id',
        ], ['missing']);
        $version = ['bail', 'required', 'integer', 'min:1'];
        if ($this->routeIs('clinic.patient-branch-requests.act')) {
            return $server + ['version' => $version];
        }

        $branch = $this->route('branch');
        $sensitive = $branch instanceof ClinicBranch && app(PatientBranchRequestPolicy::class)->abilities($this->user(), $branch)['sensitive'];
        $create = $this->routeIs('clinic.patient-branch-requests.store');

        return $server + [
            'patient_no' => $create ? ['bail', 'required', 'string', 'max:40'] : ['missing'],
            'version' => $create ? ['missing'] : $version,
            'destination_branch_id' => ['bail', 'required', 'integer', 'min:1'],
            'request_type' => ['bail', 'required', Rule::enum(PatientBranchRequestType::class)],
            'purpose' => ['bail', 'required', Rule::enum(PatientBranchRequestPurpose::class)],
            'reason' => $sensitive ? ['bail', 'nullable', 'string', 'max:2000', SafeText::rule()] : ['prohibited'],
        ];
    }
}

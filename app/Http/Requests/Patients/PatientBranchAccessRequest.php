<?php

namespace App\Http\Requests\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

abstract class PatientBranchAccessRequest extends FormRequest
{
    private const GRANT_FIELDS = [
        'id', 'clinic_id', 'patient_id', 'branch_id', 'grant_basis', 'purpose', 'grant_status',
        'granted_by', 'granted_at', 'expires_at', 'revoked_by', 'revoked_at',
    ];

    // The future routes and service must enforce clinical and grant authority before use.
    public function authorize(BranchMembershipAccess $access): bool
    {
        $actor = $this->user();
        $clinic = $this->route('clinic');
        $operatingBranch = $this->route('branch');

        return $actor instanceof User && $actor->exists && $actor->is_active && $actor->scope === 'clinic'
            && $clinic instanceof Clinic && $clinic->exists
            && $operatingBranch instanceof ClinicBranch && $operatingBranch->exists
            && (int) $operatingBranch->clinic_id === (int) $clinic->getKey()
            && $access->allows($actor, $operatingBranch);
    }

    public function attributes(): array
    {
        return [
            'patient_id' => __('Patient'),
            'branch_id' => __('Branch'),
            'grant_basis' => __('Grant basis'),
            'purpose' => __('Grant purpose'),
            'expires_at' => __('Grant expiry'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $unexpected = array_diff_key($validator->getData(), $this->rules(), ['_token' => true, '_method' => true]);
                foreach (array_keys($unexpected) as $field) {
                    $validator->errors()->add(
                        in_array($field, self::GRANT_FIELDS, true) ? $field : 'request',
                        __('This field cannot be submitted for this grant operation.'),
                    );
                }

                if ($validator->errors()->isEmpty()) {
                    $this->validateOperation($validator);
                }
            },
        ];
    }

    protected function clinicId(): int
    {
        return (int) $this->route('clinic')->getKey();
    }

    protected function boundGrant(): ?PatientBranchAccess
    {
        $key = $this->route('grant');
        if ((! is_int($key) && ! is_string($key)) || filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return null;
        }

        return PatientBranchAccess::query()->where('clinic_id', $this->clinicId())->find($key);
    }

    abstract protected function validateOperation(Validator $validator): void;
}

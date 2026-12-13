<?php

namespace App\Http\Requests\Patients;

use Illuminate\Validation\Validator;

final class RevokePatientBranchAccessRequest extends PatientBranchAccessRequest
{
    /** @return array{} */
    public function rules(): array
    {
        return [];
    }

    protected function validateOperation(Validator $validator): void
    {
        if ($this->routeIs('clinic.patient-branch-access.revoke')) {
            return; // The transaction authorizes before disclosing state.
        }

        $grant = $this->boundGrant();
        if ($grant === null) {
            $validator->errors()->add('grant', __('The selected grant is unavailable.'));
        } elseif ($grant->grant_status !== 'active') {
            $validator->errors()->add('grant', __('Only an active grant can be revoked.'));
        }
    }
}

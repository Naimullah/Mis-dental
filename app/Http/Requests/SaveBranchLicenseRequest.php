<?php

namespace App\Http\Requests;

use App\Support\SafeText;

class SaveBranchLicenseRequest extends SaveClinicLicenseRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $authority = $this->input('issuing_authority');
        if (is_string($authority)) {
            $this->merge(['issuing_authority' => SafeText::normalize($authority)]);
        }
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'legal_entity_id' => ['missing'],
            'branch_id' => ['missing'],
            'id' => ['missing'],
            'issuing_authority' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'document_storage_key' => ['missing'],
        ];
    }
}

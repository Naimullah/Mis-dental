<?php

namespace App\Http\Requests\Diagnoses;

use App\Models\Branches\ClinicBranch;
use App\Policies\DiagnosisPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class DiagnosisRequest extends FormRequest
{
    /** @return 'create'|'confirm'|'resolve'|'void' */
    public function action(): string
    {
        return match ($this->route()->getName()) {
            'clinic.diagnoses.create' => 'create',
            'clinic.diagnoses.confirm' => 'confirm',
            'clinic.diagnoses.resolve' => 'resolve',
            'clinic.diagnoses.void' => 'void',
            default => abort(403),
        };
    }

    public function authorize(DiagnosisPolicy $policy): bool
    {
        $branch = $this->route('branch');
        if (! $branch instanceof ClinicBranch) {
            return false;
        }
        $policy->authorize($this->user(), $branch, $this->action());

        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        if ($this->action() !== 'create') {
            return [];
        }

        return [
            'patient_id' => ['required', 'integer', 'min:1'],
            'examination_id' => ['nullable', 'integer', 'min:1'],
            'dentist_id' => ['required', 'integer', 'min:1'],
            'tooth_id' => ['nullable', 'integer', 'min:1', 'exists:teeth,id'],
            'diagnosis_code' => ['bail', 'required', 'string', 'max:40', 'regex:/^[A-Z0-9_]+(\.[A-Z0-9_]+)*$/'],
            'diagnosis_text' => ['bail', 'required', 'string', 'max:2000', 'regex:/\S/u', 'not_regex:/\x00/'],
            'authored_locale_code' => ['nullable', 'string', 'max:20'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method']))) {
                $validator->errors()->add('diagnosis', __('Unexpected diagnosis fields.'));
            }
        }];
    }
}

<?php

namespace App\Http\Requests\Examinations;

use App\Models\Branches\ClinicBranch;
use App\Policies\ExaminationPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ExaminationRequest extends FormRequest
{
    /** @return 'create'|'update'|'sign'|'amend' */
    public function action(): string
    {
        return match ($this->route()->getName()) {
            'clinic.examinations.create' => 'create',
            'clinic.examinations.update' => 'update',
            'clinic.examinations.sign' => 'sign',
            'clinic.examinations.amend' => 'amend',
            default => abort(403),
        };
    }

    public function authorize(ExaminationPolicy $policy): bool
    {
        $branch = $this->route('branch');
        if (! $branch instanceof ClinicBranch) {
            return false;
        }
        $policy->authorize($this->user(), $branch, $this->action());

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $text = fn (int $max) => ['bail', 'required', 'string', 'max:'.$max, 'regex:/\S/u', 'not_regex:/\x00/'];
        $notes = ['chief_complaint' => $text(2000), 'clinical_notes' => $text(8000)];
        $draft = $notes + [
            'dentist_id' => ['required', 'integer', 'min:1'],
            'appointment_id' => ['nullable', 'integer', 'min:1'],
            'examined_at' => ['required', 'date_format:Y-m-d H:i:s'],
            'authored_locale_code' => ['nullable', 'string', 'max:20'],
        ];

        return match ($this->action()) {
            'create' => $draft + ['patient_id' => ['required', 'integer', 'min:1']],
            'update' => $draft,
            'sign' => [],
            'amend' => $notes,
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method']))) {
                $validator->errors()->add('examination', __('Unexpected examination fields.'));
            }
        }];
    }
}

<?php

namespace App\Http\Requests\Patients;

use App\Policies\Patients\PatientReviewPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class PatientReviewRequest extends FormRequest
{
    public function operation(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(PatientReviewPolicy $policy): bool
    {
        $policy->authorize($this->user(), (int) $this->route('clinic'), (int) $this->route('branch'),
            $this->route('patient') === null ? null : (int) $this->route('patient'), $this->operation());

        return true;
    }

    /** @return array<string,string> */
    public function rules(): array
    {
        $rules = $this->operation() === 'create' ? [] : ['revision' => 'required|string|size:64'];
        if (in_array($this->operation(), ['create', 'update'], true)) {
            $rules += [
                'rating' => 'required|integer|between:1,5',
                'review_text' => 'required|string|max:4000|not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',
                'consent_id' => 'required|integer|min:1',
                'authored_locale_code' => 'nullable|string|max:20',
            ];
        }
        if ($this->operation() === 'publish') {
            $rules['privacy_checked'] = 'required|accepted';
        }
        if (array_diff_key($this->except('_token', '_method'), $rules)) {
            throw ValidationException::withMessages(['review' => __('Check the review fields.')]);
        }

        return $rules;
    }
}

<?php

namespace App\Http\Requests\Prescriptions;

use App\Models\Branches\ClinicBranch;
use App\Policies\PrescriptionPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class PrescriptionRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(PrescriptionPolicy $policy): bool
    {
        $branch = $this->route('branch');
        if (! $branch instanceof ClinicBranch) {
            return false;
        }
        $policy->authorize($this->user(), $branch, $this->action());

        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->query->count() || array_diff_key($this->except('_token'), $this->rules())) {
            throw ValidationException::withMessages(['prescription' => __('Check the prescription fields.')]);
        }
        if ($this->action() === 'create' && is_string($this->input('prescription_no'))) {
            $this->merge(['prescription_no' => mb_strtoupper(trim($this->input('prescription_no')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $version = ['version' => ['required', 'string', 'size:64']];
        $draft = [
            'dentist_id' => 'required|integer|min:1',
            'examination_id' => 'nullable|integer|min:1',
            'session_id' => 'nullable|integer|min:1',
            'prescribed_at' => 'required|date_format:Y-m-d H:i:s',
            'authored_locale_code' => 'nullable|string|max:20',
            'notes' => ['nullable', 'string', 'max:5000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'],
        ];

        return match ($this->action()) {
            'create' => $draft + [
                'patient_id' => 'required|integer|min:1',
                'prescription_no' => ['required', 'string', 'max:40', SafeText::rule()],
            ],
            'update' => $draft + $version,
            'cancel-draft', 'cancel-signed' => $version + ['reason' => 'required|in:duplicate,entered_in_error,replaced,no_longer_needed'],
            default => $version,
        };
    }
}

<?php

namespace App\Http\Requests\TreatmentPlans;

use App\Models\Branches\ClinicBranch;
use App\Policies\TreatmentSessionPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class TreatmentSessionRequest extends FormRequest
{
    /** @return 'create'|'update'|'start'|'complete'|'sign'|'cancel' */
    public function action(): string
    {
        return match ($this->route()->getName()) {
            'clinic.treatment_sessions.create' => 'create',
            'clinic.treatment_sessions.update' => 'update',
            'clinic.treatment_sessions.start' => 'start',
            'clinic.treatment_sessions.complete' => 'complete',
            'clinic.treatment_sessions.sign' => 'sign',
            'clinic.treatment_sessions.cancel' => 'cancel',
            default => abort(403),
        };
    }

    public function authorize(TreatmentSessionPolicy $policy): bool
    {
        $branch = $this->route('branch');
        if (! $branch instanceof ClinicBranch) {
            return false;
        }
        $policy->authorize($this->user(), $branch, $this->action());

        return true;
    }

    /** Notes that are only blank space mean no notes. */
    protected function prepareForValidation(): void
    {
        $notes = $this->input('clinical_notes');
        if (is_string($notes) && preg_match('/\A\s*\z/u', $notes) === 1) {
            $this->merge(['clinical_notes' => null]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $links = [
            'plan_id' => ['nullable', 'integer', 'min:1'],
            'appointment_id' => ['nullable', 'integer', 'min:1'],
            'room_id' => ['nullable', 'integer', 'min:1'],
        ];
        $dentist = ['integer', 'min:1'];
        $notes = ['nullable', 'string', 'max:8000', 'regex:/\S/u', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'];

        return match ($this->action()) {
            'create' => ['patient_id' => ['required', 'integer', 'min:1'], 'dentist_id' => ['required', ...$dentist], ...$links, 'clinical_notes' => $notes],
            'update' => ['dentist_id' => ['sometimes', ...$dentist], ...array_map(static fn (array $rules): array => ['sometimes', ...$rules], $links),
                'clinical_notes' => ['sometimes', ...$notes]],
            default => [],
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method']))) {
                $validator->errors()->add('treatment_session', __('Unexpected treatment session fields.'));
            }
        }];
    }
}

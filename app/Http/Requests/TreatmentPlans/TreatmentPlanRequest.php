<?php

namespace App\Http\Requests\TreatmentPlans;

use App\Models\Branches\ClinicBranch;
use App\Policies\TreatmentPlanPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class TreatmentPlanRequest extends FormRequest
{
    /** @return 'create'|'update'|'propose'|'accept'|'reject'|'start'|'complete'|'cancel'|'revise' */
    public function action(): string
    {
        return match ($this->route()->getName()) {
            'clinic.treatment_plans.create' => 'create',
            'clinic.treatment_plans.update' => 'update',
            'clinic.treatment_plans.propose' => 'propose',
            'clinic.treatment_plans.accept' => 'accept',
            'clinic.treatment_plans.reject' => 'reject',
            'clinic.treatment_plans.start' => 'start',
            'clinic.treatment_plans.complete' => 'complete',
            'clinic.treatment_plans.cancel' => 'cancel',
            'clinic.treatment_plans.revise' => 'revise',
            default => abort(403),
        };
    }

    public function authorize(TreatmentPlanPolicy $policy): bool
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
        $fields = [
            'primary_dentist_id' => ['integer', 'min:1'],
            'plan_date' => ['date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000', 'not_regex:/\x00/'],
            'consent_id' => ['nullable', 'integer', 'min:1'],
        ];

        return match ($this->action()) {
            'create' => ['patient_id' => ['required', 'integer', 'min:1'], 'primary_dentist_id' => ['required', ...$fields['primary_dentist_id']],
                'plan_date' => ['required', ...$fields['plan_date']], 'notes' => $fields['notes'], 'consent_id' => $fields['consent_id']],
            'update' => array_map(static fn (array $rules): array => ['sometimes', ...$rules], $fields),
            'propose' => ['consent_id' => $fields['consent_id']],
            default => [],
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method']))) {
                $validator->errors()->add('treatment_plan', __('Unexpected treatment plan fields.'));
            }
        }];
    }
}

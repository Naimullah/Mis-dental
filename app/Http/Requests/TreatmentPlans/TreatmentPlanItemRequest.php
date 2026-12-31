<?php

namespace App\Http\Requests\TreatmentPlans;

use App\Models\Branches\ClinicBranch;
use App\Policies\TreatmentPlanItemPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class TreatmentPlanItemRequest extends FormRequest
{
    /** @return 'create'|'update'|'complete'|'cancel' */
    public function action(): string
    {
        return match ($this->route()->getName()) {
            'clinic.treatment_plan_items.create' => 'create',
            'clinic.treatment_plan_items.update', 'clinic.treatment_plan_items.teeth.update' => 'update',
            'clinic.treatment_plan_items.complete' => 'complete',
            'clinic.treatment_plan_items.cancel' => 'cancel',
            default => abort(403),
        };
    }

    public function authorize(TreatmentPlanItemPolicy $policy): bool
    {
        $branch = $this->route('branch');
        if (! $branch instanceof ClinicBranch) {
            return false;
        }
        $policy->authorize($this->user(), $branch, $this->action());

        return true;
    }

    /** The fee is a number text with at most four decimals; the currency's own decimals are checked by the service. */
    protected function prepareForValidation(): void
    {
        if (is_int($this->input('estimated_fee'))) {
            $this->merge(['estimated_fee' => (string) $this->input('estimated_fee')]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $fields = [
            'clinic_service_id' => ['integer', 'min:1'],
            'estimated_fee' => ['string', 'regex:/\A\d{1,11}(\.\d{1,4})?\z/'],
            'currency_code' => ['string', 'regex:/\A[A-Z]{3}\z/'],
            'priority' => ['integer', 'between:1,99'],
        ];

        $teeth = ['tooth_ids' => ['array', 'list', 'max:52'], 'tooth_ids.*' => ['integer', 'min:1', 'distinct']];
        if ($this->route()->getName() === 'clinic.treatment_plan_items.teeth.update') {
            return ['tooth_ids' => ['present', ...$teeth['tooth_ids']], 'tooth_ids.*' => $teeth['tooth_ids.*']];
        }

        return match ($this->action()) {
            'create' => ['diagnosis_id' => ['required', 'integer', 'min:1'], 'clinic_service_id' => ['required', ...$fields['clinic_service_id']],
                'estimated_fee' => ['required', ...$fields['estimated_fee']], 'currency_code' => ['required', ...$fields['currency_code']],
                'priority' => ['required', ...$fields['priority']], ...$teeth],
            'update' => [...array_map(static fn (array $rules): array => ['sometimes', ...$rules], $fields),
                'tooth_ids' => ['sometimes', ...$teeth['tooth_ids']], 'tooth_ids.*' => $teeth['tooth_ids.*']],
            default => [],
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method']))) {
                $validator->errors()->add('treatment_plan_item', __('Unexpected treatment plan item fields.'));
            }
        }];
    }
}

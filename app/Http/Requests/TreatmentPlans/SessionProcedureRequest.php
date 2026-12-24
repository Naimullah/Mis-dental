<?php

namespace App\Http\Requests\TreatmentPlans;

use App\Models\Branches\ClinicBranch;
use App\Policies\SessionProcedurePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class SessionProcedureRequest extends FormRequest
{
    /** @return 'create'|'update'|'perform'|'sign'|'void'|'teeth' */
    public function action(): string
    {
        return match ($this->route()->getName()) {
            'clinic.session_procedures.create' => 'create',
            'clinic.session_procedures.update' => 'update',
            'clinic.session_procedures.perform' => 'perform',
            'clinic.session_procedures.sign' => 'sign',
            'clinic.session_procedures.void' => 'void',
            'clinic.procedure_teeth.update' => 'teeth',
            default => abort(403),
        };
    }

    public function authorize(SessionProcedurePolicy $policy): bool
    {
        $branch = $this->route('branch');
        if (! $branch instanceof ClinicBranch) {
            return false;
        }
        $policy->authorize($this->user(), $branch, $this->action());

        return true;
    }

    /** The fee is a number text with at most four decimals (the currency's own decimals are checked by the service); blank notes mean no notes. */
    protected function prepareForValidation(): void
    {
        if (is_int($this->input('actual_fee'))) {
            $this->merge(['actual_fee' => (string) $this->input('actual_fee')]);
        }
        $notes = $this->input('notes');
        if (is_string($notes) && preg_match('/\A\s*\z/u', $notes) === 1) {
            $this->merge(['notes' => null]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $text = ['string', 'regex:/\S/u', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'];
        $fields = [
            'plan_item_id' => ['nullable', 'integer', 'min:1'],
            'clinic_service_id' => ['integer', 'min:1'],
            'actual_fee' => ['string', 'regex:/\A\d{1,11}(\.\d{1,4})?\z/'],
            'currency_code' => ['string', 'regex:/\A[A-Z]{3}\z/'],
            'notes' => ['nullable', ...$text, 'max:8000'],
        ];

        $teeth = ['tooth_ids' => ['array', 'max:52'], 'tooth_ids.*' => ['integer', 'min:1', 'distinct']];

        return match ($this->action()) {
            'teeth' => ['tooth_ids' => ['present', ...$teeth['tooth_ids']], 'tooth_ids.*' => $teeth['tooth_ids.*']],
            'create' => ['plan_item_id' => $fields['plan_item_id'], 'clinic_service_id' => ['required', ...$fields['clinic_service_id']],
                'actual_fee' => ['required', ...$fields['actual_fee']], 'currency_code' => ['required', ...$fields['currency_code']], 'notes' => $fields['notes'], ...$teeth],
            'update' => array_map(static fn (array $rules): array => ['sometimes', ...$rules], $fields) + $teeth,
            'void' => ['reason' => ['required', ...$text, 'max:500']],
            default => [],
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method']))) {
                $validator->errors()->add('session_procedure', __('Unexpected session procedure fields.'));
            }
        }];
    }
}

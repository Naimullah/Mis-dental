<?php

namespace App\Http\Requests\DentalFindings;

use App\Enums\DentalFindingSeverity;
use App\Models\Branches\ClinicBranch;
use App\Policies\DentalFindingPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class DentalFindingRequest extends FormRequest
{
    /** @return 'create'|'update'|'withdraw' */
    public function action(): string
    {
        return match ($this->route()->getName()) {
            'clinic.dental_findings.create' => 'create',
            'clinic.dental_findings.update' => 'update',
            'clinic.dental_findings.withdraw' => 'withdraw',
            default => abort(403),
        };
    }

    public function authorize(DentalFindingPolicy $policy): bool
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
        $edit = [
            'severity' => ['required', Rule::enum(DentalFindingSeverity::class)],
            'notes' => ['nullable', 'string', 'max:2000', 'regex:/\S/u', 'not_regex:/\x00/'],
        ];

        return match ($this->action()) {
            'create' => $edit + [
                'examination_id' => ['required', 'integer', 'min:1'],
                'tooth_id' => ['nullable', 'integer', 'min:1', 'exists:teeth,id'],
                'surface_ids' => ['sometimes', 'array', 'list', 'max:32'],
                'surface_ids.*' => ['integer', 'min:1', 'distinct'],
                'finding_code' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9_]+$/'],
                'recorded_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            ],
            'update' => $edit,
            'withdraw' => [],
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method']))) {
                $validator->errors()->add('dental_finding', __('Unexpected dental finding fields.'));
            }
        }];
    }
}

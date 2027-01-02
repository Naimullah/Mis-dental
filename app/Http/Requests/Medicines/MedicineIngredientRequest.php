<?php

namespace App\Http\Requests\Medicines;

use App\Policies\MedicineIngredientPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class MedicineIngredientRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(MedicineIngredientPolicy $policy): bool
    {
        return $policy->allows($this->user(), $this->action());
    }

    /** @return array<string,string> */
    public function rules(): array
    {
        $id = 'required|integer|min:1';
        $rules = $this->action() === 'create'
            ? ['medicine_id' => $id, 'ingredient_id' => $id]
            : ['version' => 'required|string|size:64'];
        if ($this->action() === 'replace') {
            $rules['replacement_id'] = $id;
        }
        if ($this->query->count() || array_diff_key($this->except('_token'), $rules)) {
            throw ValidationException::withMessages(['link' => __('Check the medicine and ingredient.')]);
        }

        return $rules;
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['*' => __('Check the medicine and ingredient.')];
    }
}

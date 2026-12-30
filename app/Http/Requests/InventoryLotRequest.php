<?php

namespace App\Http\Requests;

use App\Models\Clinics\Clinic;
use App\Policies\InventoryLotPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

final class InventoryLotRequest extends FormRequest
{
    public function authorize(InventoryLotPolicy $policy): bool
    {
        $clinic = $this->route('clinic');
        if (! $clinic instanceof Clinic) {
            return false;
        }
        $policy->authorize($this->user(), $clinic, $this->isMethod('post') ? 'create' : 'update');

        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['lot_code', 'manufacturer'] as $key) {
            if (is_string($this->input($key))) {
                $text = SafeText::normalize($this->input($key));
                $this->merge([$key => $text === '' ? null : $text]);
            }
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $create = $this->isMethod('post');

        return [
            'id' => 'missing', 'clinic_id' => 'missing', 'deleted_at' => 'missing', 'branch_id' => 'missing',
            'item_id' => $create ? 'required|integer|min:1' : 'missing',
            'lot_code' => $create ? ['required', 'string', 'max:40', SafeText::rule()] : 'missing',
            'manufacturer' => ['nullable', 'string', 'max:160', SafeText::rule()],
            'expiry_date' => 'nullable|date_format:Y-m-d',
            'received_on' => 'nullable|date_format:Y-m-d',
            'location_ids' => 'sometimes|array|list',
            'location_ids.*' => 'integer|min:1|distinct',
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'lot_code.*' => __('Enter a lot code of up to 40 characters.'),
            'item_id.*' => __('Choose a lot-tracked item.'),
            'manufacturer.max' => __('Use up to 160 characters for the manufacturer.'),
            '*.date_format' => __('Enter a valid date.'),
            'location_ids.*.distinct' => __('Choose each location only once.'),
        ];
    }
}

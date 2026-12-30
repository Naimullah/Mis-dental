<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;

/** Table 160. Branch access, locations and states are checked by the service. */
final class StockTransferRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('transfer_no'))) {
            $this->merge(['transfer_no' => SafeText::normalize($this->input('transfer_no'))]);
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = array_fill_keys(['id', 'clinic_id', 'status', 'requested_by', 'approved_by', 'shipped_at', 'received_at', 'deleted_at'], ['missing']);
        if (! $this->routeIs('clinic.stock-transfers.store', 'clinic.stock-transfers.update')) {
            return $rules + array_fill_keys(['transfer_no', 'from_location_id', 'to_location_id'], ['missing']);
        }

        return $rules + [
            'transfer_no' => $this->isMethod('POST') ? ['required', 'string', 'max:40', SafeText::rule()] : ['missing'],
            'from_location_id' => ['required', 'integer', 'min:1'],
            'to_location_id' => ['required', 'integer', 'min:1', 'different:from_location_id'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            '*.missing' => __('This field cannot be changed here.'),
            'transfer_no.*' => __('Enter a transfer number of up to 40 characters.'),
            'from_location_id.*' => __('Choose an active stock location of this clinic.'),
            'to_location_id.different' => __('Choose two different locations.'),
            'to_location_id.*' => __('Choose an active stock location of this clinic.'),
        ];
    }
}

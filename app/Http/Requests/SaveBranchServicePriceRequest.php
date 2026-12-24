<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

final class SaveBranchServicePriceRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'clinic_service_id' => ['required','integer','exists:clinic_services,id'],
            'currency_code' => ['required','string','size:3','exists:currencies,code'],
            'unit_price' => ['required','numeric','min:0','max:99999999999.9999','decimal:0,4'],
            'effective_from' => ['required','date_format:Y-m-d'],
            'effective_to' => ['nullable','date_format:Y-m-d','after_or_equal:effective_from'],
            'is_active' => ['sometimes','boolean'],
        ];
    }
}

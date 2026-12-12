<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Table 47. The clinic service comes from the URL; the price may not exceed the currency's decimals. */
class SaveClinicServicePriceRequest extends FormRequest
{
    /** Access is decided by the route and the service. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'currency_code' => ['bail', 'required', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
            // Sent as text so no digit is lost on the way in.
            'unit_price' => ['bail', 'required', 'string', 'regex:/\A\d{1,11}(\.\d{1,4})?\z/', $this->currencyDecimals()],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'clinic_service_id' => ['missing'],
            'is_active' => ['missing'],
        ];
    }

    public function attributes(): array
    {
        return [
            'currency_code' => mb_strtolower(__('Currency')),
            'unit_price' => mb_strtolower(__('Unit price')),
            'effective_from' => mb_strtolower(__('Effective from')),
            'effective_to' => mb_strtolower(__('Effective to')),
        ];
    }

    private function currencyDecimals(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $code = $this->input('currency_code');
            $allowed = is_string($code) ? DB::table('currencies')->where('code', $code)->value('minor_units') : null;
            if ($allowed !== null && strlen(rtrim(explode('.', $value.'.')[1], '0')) > (int) $allowed) {
                $fail(__('This currency does not allow that many decimal places.'));
            }
        };
    }
}

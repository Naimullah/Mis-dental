<?php

namespace App\Http\Requests;

use App\Services\SubscriptionPlanPrices;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** P04.02 a price. The plan comes from the URL; the amount may not exceed the currency's decimals. */
class SaveSubscriptionPlanPriceRequest extends FormRequest
{
    public function rules(): array
    {
        $active = fn (string $table, string $column) => Rule::exists($table, $column)->where('is_active', true);

        return [
            'country_code' => ['bail', 'required', 'string', 'size:2', $active('countries', 'iso2')],
            'currency_code' => ['bail', 'required', 'string', 'size:3', $active('currencies', 'code')],
            'billing_period_months' => ['required', 'integer', Rule::in(SubscriptionPlanPrices::PERIODS)],
            // Sent as text so no digit is lost on the way in.
            'amount' => ['bail', 'required', 'string', 'regex:/\A\d{1,11}(\.\d{1,4})?\z/', $this->currencyDecimals()],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'id' => ['missing'],
            'plan_id' => ['missing'],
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

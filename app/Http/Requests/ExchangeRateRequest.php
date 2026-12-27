<?php

namespace App\Http\Requests;

use App\Policies\ExchangeRatePolicy;
use Illuminate\Foundation\Http\FormRequest;

class ExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(ExchangeRatePolicy::class)->allows($this->user(), $this->route('rate') === null ? 'create' : 'update');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'base_currency_code' => ['required', 'string', 'size:3'],
            'quote_currency_code' => ['required', 'string', 'size:3'],
            'exchange_rate' => ['bail', 'required', 'regex:/\A[0-9]{1,10}(\.[0-9]{1,10})?\z/'],
            'rate_date' => ['required', 'date_format:Y-m-d'],
            'source_name' => ['required', 'string', 'max:180', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'id' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return ['exchange_rate.regex' => __('Enter a rate above zero.')];
    }
}

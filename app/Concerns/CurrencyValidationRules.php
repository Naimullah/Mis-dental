<?php

namespace App\Concerns;

use App\Support\SafeText;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

trait CurrencyValidationRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function normalizeCurrencyInput(array $input): array
    {
        if (is_string($input['english_name'] ?? null)) {
            $input['english_name'] = SafeText::normalize($input['english_name']);
        }

        if (is_string($input['symbol'] ?? null)) {
            $symbol = SafeText::normalize($input['symbol']);
            $input['symbol'] = $symbol === '' ? null : $symbol;
        }

        return $input;
    }

    /** @return array<string, list<string|Unique|Closure>> */
    protected function currencyRules(bool $creating): array
    {
        return [
            'code' => $creating
                ? ['bail', 'required', 'string', 'regex:/\A[A-Z]{3}\z/', Rule::unique('currencies', 'code')]
                : ['missing'],
            'english_name' => ['bail', 'required', 'string', 'max:100', SafeText::rule()],
            'symbol' => ['bail', 'nullable', 'string', 'max:12', SafeText::rule()],
            'minor_units' => ['bail', 'required', 'integer', 'between:0,4'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}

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
    protected function currencyRules(bool $creating, mixed $code = null): array
    {
        $units = \App\Support\IsoCurrency::units();

        return [
            'code' => $creating
                ? ['bail', 'required', 'string', 'regex:/\A[A-Z]{3}\z/', 'in:'.implode(',', array_keys($units)), Rule::unique('currencies', 'code')]
                : ['missing'],
            'english_name' => ['bail', 'required', 'string', 'max:100', SafeText::rule()],
            'symbol' => ['bail', 'nullable', 'string', 'max:12', SafeText::rule()],
            'minor_units' => ['bail', 'required', 'integer', 'between:0,4',
                static function (string $attribute, mixed $value, Closure $fail) use ($creating, $units, $code): void {
                    if ($creating && is_string($code) && isset($units[$code]) && $units[$code] !== (int) $value) {
                        $fail(__('The currency requires :units decimal places.', ['units' => $units[$code]]));
                    }
                }],
            'is_active' => ['required', 'boolean'],
        ];
    }
}

<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Adding a language takes its code and whether it is the default; setting or clearing the default takes the flag;
 * removal takes nothing. The country and language come from the route. Authorization is done by the route's permission
 * middleware and again by the service.
 */
final class CountryLocaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $route = (string) $this->route()?->getName();

        return match (true) {
            str_ends_with($route, '.store') => ['locale_code' => ['bail', 'required', 'string', 'max:20', Rule::exists('locales', 'code')], 'is_default' => ['required', 'boolean']],
            str_ends_with($route, '.default.update') => ['is_default' => ['required', 'boolean']],
            default => [],
        };
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->query() !== [] || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected country language fields were submitted.'));
                }
            },
        ];
    }
}

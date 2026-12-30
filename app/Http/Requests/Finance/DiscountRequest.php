<?php

namespace App\Http\Requests\Finance;

use App\Enums\DiscountType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create and update take the type, value and optional reason; the state buttons take nothing. The amount, state and
 * approver are never accepted. Authorization is done by the route's branch permission middleware and again in the service.
 */
final class DiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $route = (string) $this->route()?->getName();
        if (! str_ends_with($route, '.store') && ! str_ends_with($route, '.update')) {
            return [];
        }

        return [
            'discount_type' => ['bail', 'required', 'string', Rule::in(DiscountType::values())],
            // Above zero, at most 11 integer digits and 4 decimals, never exponent notation.
            'discount_value' => ['bail', 'required', 'regex:/\A(?=[\d.]*[1-9])\d{1,11}(\.\d{1,4})?\z/'],
            'reason' => ['bail', 'nullable', 'string', 'max:500', 'regex:/\A[^\x00]*[^\x00\s\x{00A0}][^\x00]*\z/u'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'discount_type.*' => __('Select a discount type.'),
            'discount_value.*' => __('Enter a discount above zero.'),
            'reason.*' => __('Enter the reason (at most 500 characters).'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->query() !== [] || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected discount fields were submitted.'));
                }
            },
        ];
    }
}

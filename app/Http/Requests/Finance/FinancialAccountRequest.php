<?php

namespace App\Http\Requests\Finance;

use App\Models\Finance\FinancialAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create takes the scope (this branch or the whole legal entity), code, name, type, currency, identifier and the three
 * flags; the legal entity and branch ids come from the route's branch and are never accepted. Update takes name, the
 * flags and optionally a new identifier; everything else is fixed. Archive, restore and reveal take no fields.
 * Authorization is done by the route's branch permission middleware and again in the service.
 */
final class FinancialAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['code', 'currency_code'] as $field) {
            if (is_string($this->input($field))) {
                $merge[$field] = strtoupper(trim($this->input($field)));
            }
        }
        $this->merge($merge);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $route = (string) $this->route()?->getName();
        $create = str_ends_with($route, '.store');
        if (! $create && ! str_ends_with($route, '.update')) {
            return [];
        }
        $line = 'regex:/\A[^\x00-\x1F\x7F]*\S[^\x00-\x1F\x7F]*\z/u';
        $rules = [
            'account_name' => ['bail', 'required', 'string', 'max:180', $line],
            'account_identifier' => ['bail', $create ? 'required' : 'nullable', 'string', 'min:4', 'max:190', $line],
            'is_default' => ['required', 'boolean'],
            'allow_negative' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ];
        if (! $create) {
            return $rules;
        }

        return $rules + [
            'scope' => ['required', Rule::in(['branch', 'entity'])],
            'code' => ['bail', 'required', 'string', 'max:40', 'regex:/\A[A-Z0-9][A-Z0-9_-]*\z/',
                Rule::unique('financial_accounts', 'code')->where('clinic_id', (int) $this->route('clinic'))],
            'account_type' => ['bail', 'required', 'string', Rule::in(FinancialAccount::TYPES)],
            'currency_code' => ['bail', 'required', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'scope.*' => __('Select who the account belongs to.'),
            'code.unique' => __('This account code is already used in this clinic.'),
            'code.*' => __('Enter a valid account code.'),
            'account_name.*' => __('Enter the account name.'),
            'account_type.*' => __('Select a valid account type.'),
            'currency_code.*' => __('Select an active currency.'),
            'account_identifier.*' => __('Enter the account identifier (4 to 190 characters).'),
            'is_default.*' => __('Select a valid default setting.'),
            'allow_negative.*' => __('Select a valid balance setting.'),
            'is_active.*' => __('Select a valid account status.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->query() !== [] || array_diff_key($validator->getData(), $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected account fields were submitted.'));
                }
            },
        ];
    }
}

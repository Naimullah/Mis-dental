<?php

namespace App\Http\Requests\DocumentNumberingPolicies;

use App\Enums\DocumentType;
use App\Enums\NumberResetPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) takes the document type, the scope (the whole clinic or this branch) and the format. Update (PUT) takes
 * the format only: type and scope are fixed after creation and rejected. The active flag is never submitted: it changes
 * only through the activate and deactivate actions. A yearly reset needs the year in the number. Authorization is done
 * by the route's branch permission middleware and again in the service.
 */
final class DocumentNumberingPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');

        return [
            'document_type' => $create ? ['bail', 'required', 'string', Rule::in(DocumentType::values())] : ['prohibited'],
            'scope' => $create ? ['bail', 'required', 'string', Rule::in(['clinic', 'branch'])] : ['prohibited'],
            'prefix' => ['bail', 'required', 'string', 'regex:/\A[A-Z0-9][A-Z0-9-]{0,19}\z/'],
            'include_year' => ['bail', 'required', 'boolean'],
            'number_width' => ['bail', 'required', 'integer', 'between:3,12'],
            'reset_period' => ['bail', 'required', 'string', Rule::in(NumberResetPeriod::values())],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'document_type.prohibited' => __('The document type cannot be changed.'),
            'document_type.*' => __('Select a valid document type.'),
            'scope.prohibited' => __('The scope cannot be changed.'),
            'scope.*' => __('Select the whole clinic or this branch.'),
            'prefix.*' => __('Enter a prefix of 1 to 20 capital letters, digits or hyphens, starting with a letter or digit.'),
            'include_year.*' => __('Choose whether the number includes the year.'),
            'number_width.*' => __('Enter a number width of 3 to 12 digits.'),
            'reset_period.*' => __('Select never or yearly.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && $this->input('reset_period') === 'yearly' && ! $this->boolean('include_year')) {
                    $validator->errors()->add('include_year', __('A yearly reset needs the year in the number.'));
                }
            },
        ];
    }
}

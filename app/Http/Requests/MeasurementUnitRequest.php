<?php

namespace App\Http\Requests;

use App\Enums\MeasurementDimension;
use App\Models\Inventory\MeasurementUnit;
use App\Policies\MeasurementUnitPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Table 122. Code uniqueness is checked by the service. */
class MeasurementUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && app(MeasurementUnitPolicy::class)->allows($this->user(), $this->isMethod('POST') ? 'create' : 'update');
    }

    protected function prepareForValidation(): void
    {
        $clean = [];
        if (is_string($this->input('code'))) {
            $clean['code'] = strtolower(trim($this->input('code')));
        }
        if (is_string($this->input('name'))) {
            $clean['name'] = SafeText::normalize($this->input('name'));
        }
        $this->merge($clean);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            // The code is chosen once; an update may not send it.
            'code' => $this->isMethod('POST') ? ['required', 'string', 'regex:'.MeasurementUnit::CODE_PATTERN] : ['missing'],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'dimension' => ['required', Rule::enum(MeasurementDimension::class)],
            'precision' => ['required', 'integer', 'between:0,'.MeasurementUnit::MAX_PRECISION],
            'deleted_at' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.regex' => __('Use up to 40 lowercase letters, digits or underscores, starting with a letter.')];
    }
}

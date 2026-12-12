<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class SaveServiceTranslationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $name = $this->input('display_name');
        $description = $this->input('description');
        if (is_string($name)) {
            $this->merge(['display_name' => SafeText::normalize($name)]);
        }
        if (is_string($description)) {
            $description = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $description));
            $this->merge(['description' => $description === '' ? null : $description]);
        }
    }

    /** Access is decided by the route and the service. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'display_name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'description' => ['bail', 'present', 'nullable', 'string', 'max:4000', static function (string $attribute, string $value, Closure $fail): void {
                if (($problem = SafeText::problem(str_replace("\n", '', $value))) !== null) {
                    $fail($problem);
                }
            }],
            'service_id' => ['missing'],
            'locale_code' => ['missing'],
        ];
    }

    public function attributes(): array
    {
        return [
            'display_name' => mb_strtolower(__('Display name')),
            'description' => mb_strtolower(__('Description')),
        ];
    }
}

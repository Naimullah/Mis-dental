<?php

namespace App\Http\Requests;

use App\Support\SafeText;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class SaveBranchTranslationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $name = $this->input('display_name');
        $description = $this->input('public_description');
        if (is_string($name)) {
            $this->merge(['display_name' => SafeText::normalize($name)]);
        }
        if (is_string($description)) {
            $description = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $description));
            $this->merge(['public_description' => $description === '' ? null : $description]);
        }
    }

    public function rules(): array
    {
        return [
            'display_name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'public_description' => ['bail', 'nullable', 'string', 'max:4000', static function (string $attribute, string $value, Closure $fail): void {
                if (($problem = SafeText::problem(str_replace("\n", '', $value))) !== null) {
                    $fail($problem);
                }
            }],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'locale_code' => ['missing'],
        ];
    }
}

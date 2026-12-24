<?php

namespace App\Http\Requests;

use App\Enums\TemplateDocumentType;
use App\Models\Documents\DocumentTemplate;
use App\Support\SafeText;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Table 118. Permission, language and branch rules are checked by the service. */
class DocumentTemplateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $clean = [];
        if (is_string($this->input('title'))) {
            $clean['title'] = SafeText::normalize($this->input('title'));
        }
        foreach (['header_text', 'footer_text'] as $field) {
            if (is_string($this->input($field))) {
                $value = trim(str_replace("\r\n", "\n", $this->input($field)));
                $clean[$field] = $value === '' ? null : $value;
            }
        }
        foreach (['branch_id', 'numbering_system_code'] as $field) {
            if ($this->input($field) === '') {
                $clean[$field] = null;
            }
        }
        $this->merge($clean);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        // Header and footer may have lines; no other control or hidden direction characters.
        $lines = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ($problem = SafeText::problem(str_replace(["\n", "\t"], ' ', $value))) !== null) {
                $fail($problem);
            }
        };

        return [
            'code' => $creating ? ['required', 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'] : ['missing'],
            'branch_id' => $creating ? ['nullable', 'integer'] : ['missing'],
            'document_type' => ['required', Rule::enum(TemplateDocumentType::class)],
            'locale_code' => ['required', 'string', 'max:20'],
            'title' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'paper_size' => ['required', Rule::in(DocumentTemplate::PAPER_SIZES)],
            'numbering_system_code' => ['nullable', Rule::in(DocumentTemplate::DIGIT_SYSTEMS)],
            'header_text' => ['nullable', 'string', 'max:4000', $lines],
            'footer_text' => ['nullable', 'string', 'max:4000', $lines],
            'show_logo' => ['required', 'boolean'],
            'clinic_id' => ['missing'],
            'version_no' => ['missing'],
            'is_active' => ['missing'],
            'name' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.regex' => __('Use lowercase letters, digits and single hyphens.')];
    }
}

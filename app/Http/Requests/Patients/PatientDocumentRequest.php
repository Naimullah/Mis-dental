<?php

namespace App\Http\Requests\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientDocument;
use App\Policies\PatientDocumentPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PatientDocumentRequest extends FormRequest
{
    public function action(): string
    {
        return str((string) $this->route()?->getName())->afterLast('.')->toString();
    }

    public function authorize(PatientDocumentPolicy $policy): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch && ($policy->abilities($this->user(), $branch)[$this->action()] ?? false);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [];
        if (in_array($this->action(), ['supersede', 'mark-error'], true)) {
            $rules['reason'] = ['required', 'string', Rule::in(PatientDocument::REASONS)];
        }
        if (in_array($this->action(), ['upload', 'supersede'], true)) {
            $rules += [
                'file' => ['bail', 'required', 'file', 'max:10240'],
                'document_type' => ['required', 'string', Rule::in(PatientDocument::TYPES)],
                'captured_at' => ['required', 'date_format:Y-m-d H:i:s'],
                'examination_id' => ['nullable', 'integer', 'min:1'],
                'session_id' => ['nullable', 'integer', 'min:1'],
                'content_locale_code' => ['nullable', 'string', 'max:20'],
            ];
        }
        if ($this->action() === 'teeth' || (in_array($this->action(), ['upload', 'supersede'], true) && $this->has('tooth_ids'))) {
            $rules['tooth_ids'] = ['required', 'array', 'max:52'];
            $rules['tooth_ids.*'] = ['integer', 'distinct', 'min:1'];
        }
        if ($this->query->count() || array_diff_key($this->except('_token'), $rules)) {
            throw ValidationException::withMessages(['document' => __('Check the clinical document fields.')]);
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'tooth_ids.*' => __('Choose teeth from the tooth list.'),
            'reason.*' => __('Select a correction reason.'),
            'file.*' => __('Choose a valid PDF, JPEG or PNG up to 10 MiB.'),
            'captured_at.*' => __('Enter a valid capture time in UTC.'),
            'document_type.*' => __('Select a document type.'),
            'examination_id.*' => __('Check the linked clinical record.'),
            'session_id.*' => __('Check the linked clinical record.'),
            'content_locale_code.*' => __('Select an active language.'),
        ];
    }
}

<?php

namespace App\Http\Requests;

use App\Enums\EmployeeDocumentType;
use App\Services\Clinics\EmployeeDocuments;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Upload (POST) takes a file and a type; an update changes the type only. Permission is checked by route and service. */
class SaveEmployeeDocumentRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', Rule::enum(EmployeeDocumentType::class)],
            'file' => $this->isMethod('POST')
                ? ['bail', 'required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:'.EmployeeDocuments::MAX_KILOBYTES]
                : ['missing'],
            'clinic_id' => ['missing'],
            'employee_id' => ['missing'],
            'storage_key' => ['missing'],
            'mime_type' => ['missing'],
            'uploaded_by' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['document_type' => mb_strtolower(__('Document type')), 'file' => mb_strtolower(__('File'))];
    }
}

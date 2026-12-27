<?php

namespace App\Http\Requests;

use App\Enums\ExpenseDocumentType;
use App\Models\Clinics\Clinic;
use App\Policies\ExpenseDocumentPolicy;
use App\Services\Finance\ExpenseDocuments;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ExpenseDocumentRequest extends FormRequest
{
    public function authorize(ExpenseDocumentPolicy $policy): bool
    {
        $clinic = $this->route('clinic');
        if (! $clinic instanceof Clinic) {
            return false;
        }
        $access = $policy->access($this->user(), $clinic);
        $policy->parentExpense($clinic, (int) $this->route('expense'), $access[$this->routeIs('*.store') ? 'create' : 'update']);

        return true;
    }

    /** @return array<string,array<int,mixed>> */
    public function rules(): array
    {
        return [
            'document_type' => $this->routeIs('*.store', '*.update')
                ? ['required', 'string', Rule::enum(ExpenseDocumentType::class)] : ['missing'],
            'file' => $this->routeIs('*.store')
                ? ['bail', 'required', 'file', 'max:'.ExpenseDocuments::MAX_KILOBYTES, 'extensions:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png']
                : ['missing'],
        ] + array_fill_keys(['id', 'clinic_id', 'expense_id', 'storage_key', 'uploaded_by', 'created_at', 'deleted_at'], ['missing']);
    }

    public function messages(): array
    {
        return [
            'file.*' => __('Choose a PDF, JPG or PNG up to 2 MB.'),
            'document_type.*' => __('Choose a document type.'),
        ];
    }
}

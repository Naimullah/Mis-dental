<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListTeethRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'numbering' => ['bail', 'nullable', 'string', 'max:32', Rule::exists('tooth_numbering_systems', 'code')],
            'q' => ['nullable', 'string', 'max:120'],
            'dentition' => ['nullable', Rule::in(['permanent', 'primary'])],
            'sort' => ['nullable', Rule::in(['tooth_code', 'tooth_name', 'dentition_type'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50])],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ];
    }
}

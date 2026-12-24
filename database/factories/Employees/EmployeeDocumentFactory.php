<?php

namespace Database\Factories\Employees;

use App\Enums\EmployeeDocumentType;
use App\Models\Employees\EmployeeDocument;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data only: writes a row without a file or audit record. Give clinic_id and employee_id of the same clinic.
 *
 * @extends Factory<EmployeeDocument>
 */
class EmployeeDocumentFactory extends Factory
{
    protected $model = EmployeeDocument::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'document_type' => EmployeeDocumentType::Other,
            'storage_key' => fn (): string => 'employee-documents/test/'.Str::uuid(),
            'mime_type' => 'application/pdf',
            'uploaded_by' => User::factory(),
        ];
    }
}

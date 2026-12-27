<?php

namespace Database\Factories\Finance;

use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExpenseDocument> */
final class ExpenseDocumentFactory extends Factory
{
    protected $model = ExpenseDocument::class;

    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'expense_id' => Expense::factory(),
            'clinic_id' => fn (array $data) => Expense::query()->whereKey($data['expense_id'])->firstOrFail()->clinic_id,
            'uploaded_by' => fn (array $data) => Expense::query()->whereKey($data['expense_id'])->firstOrFail()->created_by,
            'document_type' => 'receipt',
        ];
    }
}

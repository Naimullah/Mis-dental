<?php

namespace Database\Factories\Finance;

use App\Models\Finance\JournalEntryLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pass `clinic_id`, `journal_entry_id` of a draft and `account_id` through `state`.
 *
 * @extends Factory<JournalEntryLine>
 */
class JournalEntryLineFactory extends Factory
{
    protected $model = JournalEntryLine::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'journal_entry_id' => 1,
            'account_id' => 1,
            'financial_account_id' => null,
            'branch_id' => null,
            'debit' => '100.0000',
            'credit' => '0.0000',
            'description' => null,
        ];
    }
}

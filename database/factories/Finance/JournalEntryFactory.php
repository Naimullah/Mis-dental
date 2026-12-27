<?php

namespace Database\Factories\Finance;

use App\Models\Finance\JournalEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<JournalEntry> */
class JournalEntryFactory extends Factory
{
    protected $model = JournalEntry::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'legal_entity_id' => 1,
            'branch_id' => null,
            'journal_no' => 'JE-'.$this->faker->unique()->numerify('######'),
            'accounting_date' => '2026-01-15',
            'currency_code' => 'AFN',
            'description' => null,
            'source_module' => 'manual',
            'source_event_key' => (string) Str::uuid(),
            'created_by' => 1,
            'created_at' => now()->utc(),
        ];
    }
}

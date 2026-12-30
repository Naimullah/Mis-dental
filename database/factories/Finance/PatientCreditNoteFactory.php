<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PatientCreditNote;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientCreditNote> */
class PatientCreditNoteFactory extends Factory
{
    protected $model = PatientCreditNote::class;

    // Supply the clinic, branch, patient, invoice, currency and creator of an issued invoice from the fixture.
    public function definition(): array
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return ['credit_note_no' => 'CN-'.fake()->unique()->numerify('######'), 'amount' => '1.0000', 'currency_code' => 'AFN',
            'status' => 'draft', 'created_at' => $now, 'updated_at' => $now];
    }
}

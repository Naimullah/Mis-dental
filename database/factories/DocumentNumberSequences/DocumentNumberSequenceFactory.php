<?php

namespace Database\Factories\DocumentNumberSequences;

use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\DocumentNumberSequences\DocumentNumberSequence;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic counters for tests only. The policy must be active (the database refuses counters for inactive ones), and
 * a counter always starts at 1; `advancedTo` then raises it one step at a time like the allocator does.
 *
 * @extends Factory<DocumentNumberSequence>
 */
class DocumentNumberSequenceFactory extends Factory
{
    protected $model = DocumentNumberSequence::class;

    public function definition(): array
    {
        return ['period_key' => 'ALL', 'current_value' => 1, 'updated_at' => now()->utc()->format('Y-m-d H:i:s')];
    }

    public function forPolicy(DocumentNumberingPolicy $policy, string $periodKey = 'ALL'): static
    {
        return $this->state(['clinic_id' => $policy->clinic_id, 'numbering_policy_id' => $policy->getKey(), 'period_key' => $periodKey]);
    }

    public function advancedTo(int $value): static
    {
        return $this->afterCreating(function (DocumentNumberSequence $sequence) use ($value): void {
            for ($next = 2; $next <= $value; $next++) {
                DB::table('document_number_sequences')->where('id', $sequence->getKey())->update(['current_value' => $next]);
            }
            $sequence->setRawAttributes([...$sequence->getAttributes(), 'current_value' => max(1, $value)], true);
        });
    }

    /** Models are guarded; the factory writes the attributes directly. */
    public function newModel(array $attributes = []): DocumentNumberSequence
    {
        return (new DocumentNumberSequence)->forceFill($attributes);
    }
}

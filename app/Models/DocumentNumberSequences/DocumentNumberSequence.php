<?php

namespace App\Models\DocumentNumberSequences;

use App\Models\Clinics\Clinic;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use Database\Factories\DocumentNumberSequences\DocumentNumberSequenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The last number issued for one numbering policy and period. Read-only here: the allocator advances the counter with
 * one atomic statement, so this model refuses updates and deletes (the database refuses them too). Nothing is mass
 * assignable; rows come from the allocator or, in tests, the factory.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $numbering_policy_id
 * @property string $period_key
 * @property int $current_value
 * @property string $updated_at
 */
class DocumentNumberSequence extends Model
{
    /** @use HasFactory<DocumentNumberSequenceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('Document number counters are advanced by the allocator only.'));
        static::deleting(static fn () => throw new LogicException('Document number counters are retained.'));
    }

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['current_value' => 'integer'];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<DocumentNumberingPolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(DocumentNumberingPolicy::class, 'numbering_policy_id');
    }
}

<?php

namespace App\Models\Clinics;

use App\Enums\ClinicContactType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Head office / branch contact details, shared by clinic-level and branch-level contacts.
 *
 * @property int $id
 * @property int $clinic_id
 * @property ClinicContactType $contact_type
 * @property string $contact_value
 * @property string $normalized_value
 * @property bool $is_primary
 * @property bool $is_public
 * @property Carbon $created_at
 * @property Carbon|null $deleted_at
 */
class ClinicContact extends Model
{
    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $attributes = ['is_primary' => false, 'is_public' => false];

    protected function casts(): array
    {
        return [
            'contact_type' => ClinicContactType::class,
            'is_primary' => 'boolean',
            'is_public' => 'boolean',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}

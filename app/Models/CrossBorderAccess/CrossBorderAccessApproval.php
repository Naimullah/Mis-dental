<?php

namespace App\Models\CrossBorderAccess;

use App\Models\Clinics\Clinic;
use Database\Factories\CrossBorderAccess\CrossBorderAccessApprovalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recorded decision about one direction of cross-border access, valid in [valid_from, valid_to) UTC.
 * It grants nothing by itself. Written only through CrossBorderApprovals.
 */
class CrossBorderAccessApproval extends Model
{
    /** @use HasFactory<CrossBorderAccessApprovalFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const STATUSES = ['pending', 'approved', 'denied', 'revoked'];

    protected $dateFormat = 'Y-m-d H:i:s';

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_datetime',
            'valid_to' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}

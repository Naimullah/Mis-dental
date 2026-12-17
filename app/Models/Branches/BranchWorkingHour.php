<?php

namespace App\Models\Branches;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One working shift of a branch on one weekday (0 = Monday ... 6 = Sunday), local branch time. */
#[Fillable(['weekday', 'shift_no', 'opens_at', 'closes_at'])]
class BranchWorkingHour extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'shift_no' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }
}

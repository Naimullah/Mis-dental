<?php

namespace App\Models\Branches;

use App\Models\Clinics\ClinicContact;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property int $branch_id */
class BranchContact extends ClinicContact
{
    protected $table = 'branch_contacts';

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class);
    }
}

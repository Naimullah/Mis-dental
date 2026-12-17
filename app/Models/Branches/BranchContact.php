<?php

namespace App\Models\Branches;

use App\Models\Clinics\ClinicContact;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchContact extends ClinicContact
{
    protected $table = 'branch_contacts';

    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class);
    }
}

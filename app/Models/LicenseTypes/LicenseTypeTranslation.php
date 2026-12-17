<?php

namespace App\Models\LicenseTypes;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[ScopedBy([HidesRemoved::class])]
class LicenseTypeTranslation extends Pivot
{
    protected $table = 'license_type_translations';

    public $timestamps = false;
}

<?php

namespace App\Models\TaxCodes;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[ScopedBy([HidesRemoved::class])]
class TaxCodeTranslation extends Pivot
{
    protected $table = 'tax_code_translations';

    public $timestamps = false;
}

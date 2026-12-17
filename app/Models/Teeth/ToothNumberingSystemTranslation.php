<?php

namespace App\Models\Teeth;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;

/** Translation rows are keyed by numbering system and locale. */
#[ScopedBy([HidesRemoved::class])]
class ToothNumberingSystemTranslation extends Model
{
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Translation rows are keyed by numbering system and locale. */
class ToothNumberingSystemTranslation extends Model
{
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;
}

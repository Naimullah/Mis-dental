<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Translation rows are keyed by tooth and locale. */
class ToothTranslation extends Model
{
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;
}

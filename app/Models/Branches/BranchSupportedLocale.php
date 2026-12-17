<?php

namespace App\Models\Branches;

use Illuminate\Database\Eloquent\Relations\Pivot;

class BranchSupportedLocale extends Pivot
{
    protected $table = 'branch_supported_locales';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'is_default' => 'boolean'];
    }
}

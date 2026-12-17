<?php

namespace App\Models\Roles;

use App\Models\Localization\Locale;
use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property int $role_id
 * @property string $locale_code
 * @property string $display_name
 * @property string|null $description
 */
#[ScopedBy([HidesRemoved::class])]
class RoleTranslation extends Pivot
{
    protected $table = 'role_translations';

    public $timestamps = false;

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }
}

<?php

namespace App\Models\Permissions;

use App\Models\Localization\Locale;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\Permissions\PermissionTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[ScopedBy([HidesRemoved::class])]
class PermissionTranslation extends Pivot
{
    /** @use HasFactory<PermissionTranslationFactory> */
    use HasFactory;

    protected $table = 'permission_translations';

    public $timestamps = false;

    /** @return BelongsTo<Permission, $this> */
    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class);
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }
}

<?php

namespace App\Models\Teeth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Catalog rows are keyed by tooth and system. Migrations maintain them. */
class ToothNumberMapping extends Model
{
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Tooth number mappings are read-only; change them with a migration.');
        };
        static::saving($refuse);
        static::deleting($refuse);
    }

    public function tooth(): BelongsTo
    {
        return $this->belongsTo(Tooth::class);
    }

    public function numberingSystem(): BelongsTo
    {
        return $this->belongsTo(ToothNumberingSystem::class, 'numbering_system_code');
    }
}

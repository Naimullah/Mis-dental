<?php

namespace App\Models\Teeth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Shared FDI tooth catalog maintained by migrations. */
class Tooth extends Model
{
    protected $table = 'teeth';

    public $timestamps = false;

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Teeth are a shared catalog; change them with a migration.');
        };
        static::saving($refuse);
        static::deleting($refuse);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(ToothTranslation::class);
    }
}

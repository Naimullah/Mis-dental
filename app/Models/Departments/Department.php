<?php

namespace App\Models\Departments;

use App\Models\Clinics\Clinic;
use App\Models\Positions\Position;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** T05.01 a clinic department. Written only through Departments; never deleted. */
class Department extends Model
{
    public $timestamps = false;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}

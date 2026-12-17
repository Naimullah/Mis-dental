<?php

namespace App\Models\Genders;

use Database\Factories\Genders\GenderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['english_name', 'is_active'])]
class Gender extends Model
{
    /** @use HasFactory<GenderFactory> */
    use HasFactory;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

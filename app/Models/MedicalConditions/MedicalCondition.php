<?php

namespace App\Models\MedicalConditions;

use Database\Factories\MedicalConditions\MedicalConditionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['code', 'name', 'is_active'])]
class MedicalCondition extends Model
{
    /** @use HasFactory<MedicalConditionFactory> */
    use HasFactory, SoftDeletes;

    public const PROTECTED_CODES = ['DIABETES', 'HYPERTENSION', 'ASTHMA', 'HEART_DISEASE'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

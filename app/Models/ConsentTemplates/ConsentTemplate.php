<?php

namespace App\Models\ConsentTemplates;

use App\Models\Clinics\Clinic;
use Database\Factories\ConsentTemplates\ConsentTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['consent_code', 'consent_type', 'is_active'])]
class ConsentTemplate extends Model
{
    /** @use HasFactory<ConsentTemplateFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = ['is_active' => false];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /**
     * @param  Builder<ConsentTemplate>  $query
     * @return Builder<ConsentTemplate>
     */
    public function scopeForClinic(Builder $query, int $clinicId): Builder
    {
        return $query->where('consent_templates.clinic_id', $clinicId);
    }
}

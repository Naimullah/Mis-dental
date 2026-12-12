<?php

namespace App\Models;

use App\Enums\BirthDatePrecision;
use App\Enums\PatientStatus;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['first_name', 'last_name', 'father_name', 'birth_date', 'birth_date_precision'])]
class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'birth_date' => 'immutable_date:Y-m-d',
            'birth_date_precision' => BirthDatePrecision::class,
            'status' => PatientStatus::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function registrationBranch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'registered_at_branch_id');
    }

    public function preferredLocale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'preferred_locale_code');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class, 'gender_code');
    }
}

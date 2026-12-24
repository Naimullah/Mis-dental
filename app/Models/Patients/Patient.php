<?php

namespace App\Models\Patients;

use App\Enums\BirthDatePrecision;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Genders\Gender;
use App\Models\Localization\Locale;
use App\Models\Users\User;
use Database\Factories\Patients\PatientFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $registered_at_branch_id
 * @property PatientStatus $status
 * @property string $first_name
 * @property string $last_name
 * @property int|null $updated_by
 */
#[Hidden(['first_name', 'last_name', 'father_name', 'birth_date', 'birth_date_precision', 'occupation', 'blood_group', 'gender_code', 'preferred_locale_code'])]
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

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function registrationBranch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'registered_at_branch_id');
    }

    /** @return BelongsTo<Locale, $this> */
    public function preferredLocale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'preferred_locale_code');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return BelongsTo<Gender, $this> */
    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class, 'gender_code');
    }
}

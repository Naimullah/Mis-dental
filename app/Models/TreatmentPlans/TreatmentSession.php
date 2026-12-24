<?php

namespace App\Models\TreatmentPlans;

use App\Enums\TreatmentSessionStatus;
use App\Models\Appointments\Appointment;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Factories\TreatmentPlans\TreatmentSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One visit of a patient to a dentist at a branch, optionally for a treatment plan, an appointment and a room. Plan,
 * appointment, dentist and room change only while planned; the start and end times are set once by the service's named
 * actions; the clinical notes change until signing and are sensitive: hidden from serialization and never audited. Signed
 * and cancelled sessions never change. There is no soft delete.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int|null $plan_id
 * @property int|null $appointment_id
 * @property int $dentist_id
 * @property int|null $room_id
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property TreatmentSessionStatus $status
 * @property string|null $clinical_notes
 * @property int $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $signed_at
 * @property int|null $signed_by
 */
#[Fillable(['plan_id', 'appointment_id', 'dentist_id', 'room_id', 'clinical_notes'])]
class TreatmentSession extends Model
{
    /** @use HasFactory<TreatmentSessionFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $hidden = ['clinical_notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'completed_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime',
            'signed_at' => 'datetime', 'status' => TreatmentSessionStatus::class,
        ];
    }

    /** @return BelongsTo<TreatmentPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlan::class, 'plan_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @return BelongsTo<ClinicRoom, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(ClinicRoom::class, 'room_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    /** @return HasMany<TreatmentSessionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TreatmentSessionEvent::class, 'session_id')->orderBy('id');
    }
}

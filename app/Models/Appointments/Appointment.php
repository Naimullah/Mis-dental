<?php

namespace App\Models\Appointments;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Factories\Appointments\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An appointment of one patient with one dentist at one branch. Clinic, branch, patient, number, source and creator are
 * set once; the status changes only through the service's named actions; the rest is editable while the status allows
 * it. Times are stored in UTC. The reason is sensitive: it is hidden from serialization and never audited.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $dentist_id
 * @property int|null $room_id
 * @property int $clinic_service_id
 * @property string $appointment_no
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property AppointmentStatus $status
 * @property AppointmentSource $source
 * @property Carbon|null $pending_expires_at
 * @property string|null $reason
 * @property int $created_by
 */
#[Fillable(['dentist_id', 'room_id', 'clinic_service_id', 'starts_at', 'ends_at', 'reason'])]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use HasFactory, SoftDeletes;

    /** @var list<string> */
    protected $hidden = ['reason'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'pending_expires_at' => 'datetime',
            'status' => AppointmentStatus::class,
            'source' => AppointmentSource::class,
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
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

    /**
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('appointments.clinic_id', $clinicId)->where('appointments.branch_id', $branchId);
    }
}

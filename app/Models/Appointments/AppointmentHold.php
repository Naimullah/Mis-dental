<?php

namespace App\Models\Appointments;

use App\Enums\AppointmentHoldStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use Database\Factories\Appointments\AppointmentHoldFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use LogicException;
use SensitiveParameter;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $dentist_id
 * @property int $patient_id
 * @property int|null $room_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property Carbon $expires_at
 * @property AppointmentHoldStatus $status
 */
class AppointmentHold extends Model
{
    /** @use HasFactory<AppointmentHoldFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $hidden = ['hold_token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'expires_at' => 'datetime',
            'status' => AppointmentHoldStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $hold): void {
            if ($hold->isDirty('hold_token_hash')) {
                throw new LogicException('A hold token cannot be changed.');
            }
        });
    }

    // Use the transaction's PDO connection so the digest never becomes a Laravel query event or log binding.
    protected function insertAndSetId(Builder $query, #[SensitiveParameter] $attributes): void
    {
        $base = $query->getQuery();
        $connection = $this->getConnection();
        $sql = $base->getGrammar()->compileInsert($base, [$attributes]);
        $pdo = $connection->getPdo();
        $statement = $pdo->prepare($sql);
        $statement->execute($connection->prepareBindings(array_values($attributes)));
        $this->setAttribute($this->getKeyName(), (int) $pdo->lastInsertId());
        $connection->recordsHaveBeenModified();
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

    /**
     * @param  Builder<AppointmentHold>  $query
     * @return Builder<AppointmentHold>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('appointment_holds.clinic_id', $clinicId)->where('appointment_holds.branch_id', $branchId);
    }
}

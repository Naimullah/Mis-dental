<?php

namespace App\Models\DentistSchedules;

use App\Enums\DentistScheduleStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\Clinics\Clinic;
use Database\Factories\DentistSchedules\DentistScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A weekly working period of one dentist at one branch (weekday ISO 1-7, branch-local "HH:MM" times).
 * Clinic, branch, dentist and weekday are set once; the status changes only through the service's named actions.
 * Rows are archived, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $dentist_id
 * @property int $weekday
 * @property string $starts_at_local
 * @property string $ends_at_local
 * @property int $slot_minutes
 * @property string $effective_from
 * @property string|null $effective_to
 * @property DentistScheduleStatus $status
 * @property int|null $room_id
 */
#[Fillable(['starts_at_local', 'ends_at_local', 'slot_minutes', 'effective_from', 'effective_to', 'room_id'])]
class DentistSchedule extends Model
{
    /** @use HasFactory<DentistScheduleFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = ['status' => 'inactive'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'slot_minutes' => 'integer',
            'status' => DentistScheduleStatus::class,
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

    /** @return BelongsTo<ClinicRoom, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(ClinicRoom::class, 'room_id');
    }

    /**
     * @param  Builder<DentistSchedule>  $query
     * @return Builder<DentistSchedule>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('dentist_schedules.clinic_id', $clinicId)->where('dentist_schedules.branch_id', $branchId);
    }
}

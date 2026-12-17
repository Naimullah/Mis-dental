<?php

namespace App\Models\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Users\User;
use Database\Factories\Appointments\AppointmentEventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One status change of an appointment (or its booking, when there is no previous status). Append-only: rows are set
 * once through the service and can never be updated or deleted, in the model or in the database. Nothing is mass
 * assignable. The note is private: hidden from serialization and never audited. Times are stored in UTC.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $appointment_id
 * @property AppointmentStatus|null $previous_status
 * @property AppointmentStatus $new_status
 * @property int $actor_user_id
 * @property Carbon $occurred_at
 * @property string|null $note
 */
class AppointmentEvent extends Model
{
    /** @use HasFactory<AppointmentEventFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @var list<string> */
    protected $hidden = ['note'];

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('Appointment events are append-only.'));
        static::deleting(static fn () => throw new LogicException('Appointment events are append-only.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'previous_status' => AppointmentStatus::class,
            'new_status' => AppointmentStatus::class,
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @param  Builder<AppointmentEvent>  $query
     * @return Builder<AppointmentEvent>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('appointment_events.clinic_id', $clinicId)->where('appointment_events.branch_id', $branchId);
    }
}

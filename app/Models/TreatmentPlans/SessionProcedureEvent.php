<?php

namespace App\Models\TreatmentPlans;

use App\Enums\SessionProcedureStatus;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step in the state history of a session procedure (the first record has no from status). Append-only: the database
 * refuses changes and deletes. Written only by the session procedure service. A void also stores its written reason,
 * which is clinical text: hidden from serialization and never audited.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $procedure_id
 * @property SessionProcedureStatus|null $from_status
 * @property SessionProcedureStatus $to_status
 * @property int $actor_id
 * @property Carbon $occurred_at
 * @property string|null $reason
 */
class SessionProcedureEvent extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var list<string> */
    protected $hidden = ['reason'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'from_status' => SessionProcedureStatus::class, 'to_status' => SessionProcedureStatus::class];
    }

    /** @return BelongsTo<SessionProcedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(SessionProcedure::class, 'procedure_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

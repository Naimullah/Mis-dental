<?php

namespace App\Models\TreatmentPlans;

use App\Enums\TreatmentSessionStatus;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step in the state history of a treatment session (the first record has no from status). Append-only: the database
 * refuses changes and deletes. Written only by the treatment session service. It holds no clinical text.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $session_id
 * @property TreatmentSessionStatus|null $from_status
 * @property TreatmentSessionStatus $to_status
 * @property int $actor_id
 * @property Carbon $occurred_at
 */
class TreatmentSessionEvent extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'from_status' => TreatmentSessionStatus::class, 'to_status' => TreatmentSessionStatus::class];
    }

    /** @return BelongsTo<TreatmentSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(TreatmentSession::class, 'session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

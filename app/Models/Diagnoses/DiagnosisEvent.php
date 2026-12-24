<?php

namespace App\Models\Diagnoses;

use App\Enums\DiagnosisStatus;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step in the state history of a diagnosis (the first record has no from status). Append-only: the database
 * refuses changes and deletes. Written only by the diagnosis service. It holds no clinical text.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $diagnosis_id
 * @property DiagnosisStatus|null $from_status
 * @property DiagnosisStatus $to_status
 * @property int $actor_id
 * @property Carbon $occurred_at
 */
class DiagnosisEvent extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'from_status' => DiagnosisStatus::class, 'to_status' => DiagnosisStatus::class];
    }

    /** @return BelongsTo<Diagnosis, $this> */
    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

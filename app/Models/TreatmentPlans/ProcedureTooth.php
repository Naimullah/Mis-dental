<?php

namespace App\Models\TreatmentPlans;

use App\Models\Teeth\Tooth;
use App\Models\Users\User;
use Database\Factories\TreatmentPlans\ProcedureToothFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One tooth a session procedure covers. Keyed by procedure and tooth (no single id). Links are only added or removed
 * by the procedure tooth service, with the query builder, while the procedure is planned: this model refuses updates
 * and deletes, and the database refuses them once the procedure is performed, signed or voided.
 *
 * @property int $procedure_id
 * @property int $tooth_id
 * @property int $clinic_id
 * @property int $created_by
 * @property Carbon $created_at
 */
class ProcedureTooth extends Model
{
    /** @use HasFactory<ProcedureToothFactory> */
    use HasFactory;

    protected $table = 'procedure_teeth';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Procedure teeth are added and removed by the procedure tooth service only.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<SessionProcedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(SessionProcedure::class, 'procedure_id');
    }

    /** @return BelongsTo<Tooth, $this> */
    public function tooth(): BelongsTo
    {
        return $this->belongsTo(Tooth::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

<?php

namespace App\Models\Laboratory;

use App\Enums\LaboratoryCaseStatus;
use Carbon\CarbonInterface;
use Database\Factories\Laboratory\LaboratoryCaseEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Table 150: one status change of a laboratory case. Written through LaboratoryCaseHistory; append-only.
 * `note` is sensitive.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $case_id
 * @property LaboratoryCaseStatus|null $previous_status
 * @property LaboratoryCaseStatus $new_status
 * @property int $actor_user_id
 * @property string|null $note
 * @property CarbonInterface $occurred_at
 */
final class LaboratoryCaseEvent extends Model
{
    /** @use HasFactory<LaboratoryCaseEventFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $hidden = ['note'];

    protected static function booted(): void
    {
        $refuse = static fn (): never => throw new LogicException('Laboratory case events are append-only.');
        self::updating($refuse);
        self::deleting($refuse);
    }

    protected static function newFactory(): LaboratoryCaseEventFactory
    {
        return LaboratoryCaseEventFactory::new();
    }

    protected function casts(): array
    {
        return ['previous_status' => LaboratoryCaseStatus::class, 'new_status' => LaboratoryCaseStatus::class,
            'occurred_at' => 'datetime', 'clinic_id' => 'integer', 'case_id' => 'integer', 'actor_user_id' => 'integer'];
    }
}

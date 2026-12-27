<?php

namespace App\Models\Laboratory;

use App\Enums\LaboratoryCaseStatus;
use Carbon\CarbonInterface;
use Database\Factories\Laboratory\LaboratoryCaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 148: a patient's work ordered from a dental laboratory. Written through LaboratoryCases; never deleted.
 * The material specification keeps the words it was written in; `notes` is sensitive.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $dentist_id
 * @property int $laboratory_id
 * @property int|null $plan_item_id
 * @property string $case_no
 * @property string $work_type
 * @property string|null $material_specification
 * @property string|null $shade_code
 * @property CarbonInterface|null $sent_at
 * @property CarbonInterface|null $expected_back_at
 * @property CarbonInterface|null $received_at
 * @property LaboratoryCaseStatus $status
 * @property string|null $notes
 * @property CarbonInterface $created_at
 * @property string|null $authored_locale_code
 * @property int|null $remake_of_case_id
 */
final class LaboratoryCase extends Model
{
    /** @use HasFactory<LaboratoryCaseFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['dentist_id', 'laboratory_id', 'plan_item_id', 'work_type', 'material_specification',
        'shade_code', 'expected_back_at', 'notes', 'authored_locale_code'];

    protected $hidden = ['notes'];

    protected static function newFactory(): LaboratoryCaseFactory
    {
        return LaboratoryCaseFactory::new();
    }

    protected function casts(): array
    {
        return [
            'status' => LaboratoryCaseStatus::class, 'sent_at' => 'datetime', 'expected_back_at' => 'datetime',
            'received_at' => 'datetime', 'created_at' => 'datetime', 'clinic_id' => 'integer', 'branch_id' => 'integer',
            'patient_id' => 'integer', 'dentist_id' => 'integer', 'laboratory_id' => 'integer', 'plan_item_id' => 'integer',
            'remake_of_case_id' => 'integer',
        ];
    }

    // Keep the clinic predicate on Eloquent updates.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}

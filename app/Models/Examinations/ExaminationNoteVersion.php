<?php

namespace App\Models\Examinations;

use App\Enums\ExaminationStatus;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One retained version of an examination's text, written when it is signed (version 1) and every time it is amended.
 * Append-only: the database refuses changes and deletes. The two texts are sensitive clinical text: hidden from
 * serialization and never audited. Written only by the examination service.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $examination_id
 * @property int $version_no
 * @property ExaminationStatus $status
 * @property int $dentist_id
 * @property string $chief_complaint
 * @property string $clinical_notes
 * @property Carbon $examined_at
 * @property string|null $authored_locale_code
 * @property int $saved_by
 * @property Carbon $saved_at
 */
class ExaminationNoteVersion extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var list<string> */
    protected $hidden = ['chief_complaint', 'clinical_notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['examined_at' => 'datetime', 'saved_at' => 'datetime', 'status' => ExaminationStatus::class];
    }

    /** @return BelongsTo<Examination, $this> */
    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class);
    }

    /** @return BelongsTo<User, $this> */
    public function saver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saved_by');
    }
}

<?php

namespace App\Models\Clinics;

use Database\Factories\Clinics\ClinicUiTranslationOverrideFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $updated_at
 * @property int $id
 * @property int $clinic_id
 * @property string $locale_code
 * @property string $translation_key
 * @property string $message_text
 * @property string $review_status
 * @property int|null $reviewed_by_user_id
 */
class ClinicUiTranslationOverride extends Model
{
    /** @use HasFactory<ClinicUiTranslationOverrideFactory> */
    use HasFactory;

    use SoftDeletes;

    protected static function booted(): void
    {
        static::forceDeleting(static fn (): bool => false);
    }

    public const CREATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['locale_code', 'translation_key', 'message_text'];

    public function reviewVersion(): string
    {
        return hash('sha256', serialize([
            $this->id, $this->getRawOriginal('deleted_at'), $this->message_text, $this->review_status, $this->getRawOriginal('updated_at'),
        ]));
    }
}

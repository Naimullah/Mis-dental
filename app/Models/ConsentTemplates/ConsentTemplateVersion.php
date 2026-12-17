<?php

namespace App\Models\ConsentTemplates;

use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Database\Factories\ConsentTemplates\ConsentTemplateVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $template_id
 * @property string $locale_code
 * @property string $version_code
 * @property string $text_hash
 * @property string $content_storage_key
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 * @property int $created_by
 * @property int|null $updated_by
 *
 * One published wording of a consent template in one locale. Never deleted; the wording, hash and key are fixed
 * for ever and the storage key is hidden and never serialized. Ending a version sets `effective_to` once (exclusive).
 */
#[Hidden(['content_storage_key'])]
class ConsentTemplateVersion extends Model
{
    /** @use HasFactory<ConsentTemplateVersionFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date:Y-m-d',
            'effective_to' => 'immutable_date:Y-m-d',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ConsentTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ConsentTemplate::class, 'template_id')->withTrashed();
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<ConsentTemplateVersion>  $query
     * @return Builder<ConsentTemplateVersion>
     */
    public function scopeForClinic(Builder $query, int $clinicId): Builder
    {
        return $query->where('consent_template_versions.clinic_id', $clinicId);
    }

    /** The private-disk key of a version's text. */
    public static function storageKey(int $clinicId, int $templateId, string $localeCode, string $versionCode): string
    {
        return "consent-templates/{$clinicId}/{$templateId}/{$localeCode}/{$versionCode}.txt";
    }
}

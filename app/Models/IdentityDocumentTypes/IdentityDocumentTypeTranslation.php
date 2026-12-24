<?php

namespace App\Models\IdentityDocumentTypes;

use App\Models\Localization\Locale;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\IdentityDocumentTypes\IdentityDocumentTypeTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[ScopedBy([HidesRemoved::class])]
class IdentityDocumentTypeTranslation extends Pivot
{
    /** @use HasFactory<IdentityDocumentTypeTranslationFactory> */
    use HasFactory;

    protected $casts = ['deleted_at' => 'immutable_datetime'];

    /** @return BelongsTo<IdentityDocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(IdentityDocumentType::class, 'document_type_id');
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }

    protected $table = 'identity_document_type_translations';

    public $timestamps = false;
}

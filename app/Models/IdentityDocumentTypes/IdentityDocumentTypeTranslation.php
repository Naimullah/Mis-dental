<?php

namespace App\Models\IdentityDocumentTypes;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[ScopedBy([HidesRemoved::class])]
class IdentityDocumentTypeTranslation extends Pivot
{
    protected $table = 'identity_document_type_translations';

    public $timestamps = false;
}

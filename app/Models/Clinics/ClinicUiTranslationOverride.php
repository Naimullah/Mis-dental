<?php

namespace App\Models\Clinics;

use Illuminate\Database\Eloquent\Model;

class ClinicUiTranslationOverride extends Model
{
    public const CREATED_AT = null;

    protected $fillable = ['locale_code', 'translation_key', 'message_text'];

    public function reviewVersion(): string
    {
        return hash('sha256', serialize([
            $this->id, $this->message_text, $this->review_status, $this->getRawOriginal('updated_at'),
        ]));
    }
}

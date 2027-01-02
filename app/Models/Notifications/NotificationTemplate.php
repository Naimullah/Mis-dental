<?php

namespace App\Models\Notifications;

use Database\Factories\Notifications\NotificationTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class NotificationTemplate extends Model
{
    /** @use HasFactory<NotificationTemplateFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['event_code', 'channel', 'locale_code', 'subject', 'body_template', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    // Keep the clinic predicate on Eloquent updates, soft deletes and restores.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'));
    }
}

<?php

namespace App\Models\Notifications;

use App\Enums\NotificationDeliveryStatus;
use Database\Factories\Notifications\NotificationDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $template_id
 * @property int $patient_id
 * @property string $channel
 * @property string|null $error_code
 * @property string|null $rendered_content_hash
 * @property NotificationDeliveryStatus $status
 */
final class NotificationDelivery extends Model
{
    /** @use HasFactory<NotificationDeliveryFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $hidden = ['provider_ref', 'rendered_content_hash', 'patient_id', 'template_id', 'clinic_id', 'branch_id'];
    protected $casts = ['status' => NotificationDeliveryStatus::class];
}

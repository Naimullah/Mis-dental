<?php

namespace App\Models\Branches;

use Database\Factories\Branches\BranchSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int|null $print_template_id
 */
class BranchSetting extends Model
{
    /** @use HasFactory<BranchSettingFactory> */
    use HasFactory;

    public const OVERRIDES = [
        'booking_buffer_minutes',
        'online_booking_enabled',
        'room_conflict_checks',
        'local_calendar_code',
        'invoice_due_days',
        'print_template_id',
    ];

    protected $fillable = self::OVERRIDES;

    protected static function newFactory(): BranchSettingFactory
    {
        return BranchSettingFactory::new();
    }

    protected function casts(): array
    {
        return [
            'booking_buffer_minutes' => 'integer',
            'online_booking_enabled' => 'boolean',
            'room_conflict_checks' => 'boolean',
            'invoice_due_days' => 'integer',
            'print_template_id' => 'integer',
        ];
    }
}

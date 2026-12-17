<?php

namespace App\Models\Branches;

use Illuminate\Database\Eloquent\Model;

class BranchSetting extends Model
{
    public const OVERRIDES = [
        'booking_buffer_minutes',
        'online_booking_enabled',
        'room_conflict_checks',
        'local_calendar_code',
        'invoice_due_days',
        'print_template_id',
    ];

    protected $fillable = self::OVERRIDES;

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
